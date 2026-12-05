<?php

declare(strict_types=1);

namespace ItPack\RunIt\Application\Publication;

use Closure;
use InvalidArgumentException;
use ItPack\RunIt\Contract\Application\Publication\BatchFlushObserverInterface;
use ItPack\RunIt\Contract\Application\Publication\BufferedArtifactPublisherInterface;
use ItPack\RunIt\Contract\Application\Publication\InternalHealthReporterInterface;
use ItPack\RunIt\Contract\Domain\ExecutionArtifactInterface;
use ItPack\RunIt\Contract\Domain\ObservationInterface;
use ItPack\RunIt\Contract\Domain\SnapshotInterface;
use ItPack\RunIt\Contract\Port\ArtifactByteEstimatorInterface;
use ItPack\RunIt\Contract\Port\ArtifactPublisherInterface;
use ItPack\RunIt\Contract\Port\CloseablePublisherInterface;
use ItPack\RunIt\Contract\Port\FlushablePublisherInterface;
use ItPack\RunIt\Contract\Port\MonotonicClockInterface;
use ItPack\RunIt\Domain\Shared\Duration;
use RuntimeException;
use Throwable;

/**
 * Artifact publisher that buffers artifacts and flushes them in bounded batches.
 *
 * The buffer is bounded by item count and estimated bytes, not actual process memory.
 * When it is full the configured {@see OverflowStrategy}
 * decides what to drop. Flush emits at most `batchSize` non-expired artifacts; `close()`
 * flushes within `shutdownFlushBudget` and drops whatever remains. Dropped and expired
 * artifacts are reported to the internal health reporter so loss stays observable without
 * re-entering the guarded pipeline.
 *
 * All time — wall-clock bookkeeping, monotonic self-timing, and blocking deadlines —
 * flows through the {@see MonotonicClockInterface} port, and the overflow wait goes
 * through an injectable sleep seam, so overflow behavior is deterministic under test.
 *
 * @see https://w3id.org/itpack/runit#Execution
 */
final class BufferedArtifactPublisher implements
    ArtifactPublisherInterface,
    FlushablePublisherInterface,
    CloseablePublisherInterface,
    BufferedArtifactPublisherInterface
{
    private const string KEY_ATTRIBUTE = 'artifact';

    private const string KEY_ENQUEUED = 'enqueued';

    private const string KEY_BYTES = 'bytes';

    private const string KEY_PRIORITY = 'priority';

    private const int BLOCK_BUDGET_MICROSECONDS = 2000;

    /**
     * Priority tiers for the DropLowPriority overflow strategy: high-priority
     * artifacts are error observations and terminal snapshots.
     */
    private const int PRIORITY_HIGH = 1;

    private const int PRIORITY_LOW = 0;

    private const int SLEEP_QUANTUM_MICROSECONDS = 100;

    private const int COMPACTION_HOLES = 1024;

    /**
     * @var array<int, array{artifact: ExecutionArtifactInterface, enqueued: int, bytes: int, priority: int}>
     */
    private array $buffer = [];

    private int $head = 0;

    private int $tail = 0;

    private int $estimatedBytes = 0;

    private int $droppedCount = 0;

    private bool $reportingDrop = false;

    private int $reentrantDrops = 0;

    private int $lastFlushEpoch;

    private readonly Closure $sleep;

    /**
     * @param Closure(int $microseconds): void|null $sleep injectable wait for the blocking overflow strategy
     */
    public function __construct(
        private readonly BufferConfiguration $config,
        private readonly ArtifactPublisherInterface $inner,
        private readonly MonotonicClockInterface $clock,
        private readonly ArtifactByteEstimatorInterface $byteEstimator,
        private readonly ?InternalHealthReporterInterface $health = null,
        private readonly ?BatchFlushObserverInterface $observer = null,
        ?Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (int $microseconds): void {
            usleep($microseconds);
        };
        $now = $this->clock->nowSeconds();
        $this->lastFlushEpoch = $now;
    }

    public function publish(ExecutionArtifactInterface $artifact): void
    {
        if ($this->reportingDrop) {
            ++$this->droppedCount;
            ++$this->reentrantDrops;

            return;
        }

        $item = $this->toItem($artifact);

        if ($item[self::KEY_BYTES] > $this->config->maxEstimatedBytes || $this->config->maxItems === 0) {
            if ($this->config->overflow === OverflowStrategy::Fail) {
                $this->failOverflow($item);
            }

            $this->reportDrop($artifact);

            return;
        }

        if (!$this->fits($item[self::KEY_BYTES])) {
            $this->applyOverflow($item);

            $this->checkIntervalFlush();

            return;
        }

        $this->appendIncoming($item);

        $this->checkIntervalFlush();
    }

    /**
     * @throws Throwable
     */
    public function flush(): void
    {
        $start = $this->clock->monotonicNanoseconds();
        $this->lastFlushEpoch = $this->clock->nowSeconds();
        $flushed = $this->drain($this->config->batchSize);
        $this->observe($flushed, $start);
    }

    /**
     * @throws Throwable
     */
    public function close(): void
    {
        $start = $this->clock->monotonicNanoseconds();
        $flushed = $this->drain($this->config->shutdownFlushBudget);

        while ($this->buffer !== []) {
            $item = $this->takeFirst();
            $this->reportDrop($item[self::KEY_ATTRIBUTE]);
        }

        $this->observe($flushed, $start);
    }

    public function bufferedCount(): int
    {
        return count($this->buffer);
    }

    public function droppedCount(): int
    {
        return $this->droppedCount;
    }

    public function estimatedBytes(): int
    {
        return $this->estimatedBytes;
    }

    /**
     * @return array{artifact: ExecutionArtifactInterface, enqueued: int, bytes: int, priority: int}
     */
    private function toItem(ExecutionArtifactInterface $artifact): array
    {
        $enqueued = $this->clock->nowSeconds();
        $bytes = $this->byteEstimator->estimate($artifact);
        if ($bytes < 0) {
            throw new InvalidArgumentException('Artifact byte estimate must not be negative.');
        }

        return [
            self::KEY_ATTRIBUTE => $artifact,
            self::KEY_ENQUEUED => $enqueued,
            self::KEY_BYTES => $bytes,
            self::KEY_PRIORITY => $this->priorityOf($artifact),
        ];
    }

    private function priorityOf(ExecutionArtifactInterface $artifact): int
    {
        if ($artifact instanceof ObservationInterface && $artifact->severity()->isError()) {
            return self::PRIORITY_HIGH;
        }

        if ($artifact instanceof SnapshotInterface && $artifact->classification()->isTerminal()) {
            return self::PRIORITY_HIGH;
        }

        return self::PRIORITY_LOW;
    }

    private function fits(int $bytes): bool
    {
        return count($this->buffer) < $this->config->maxItems
            && $bytes <= $this->config->maxEstimatedBytes - $this->estimatedBytes;
    }

    /**
     * @param array{artifact: ExecutionArtifactInterface, enqueued: int, bytes: int, priority: int} $incoming
     */
    private function applyOverflow(array $incoming): bool
    {
        /** @noinspection PhpVoidFunctionResultUsedInspection */
        return match ($this->config->overflow) {
            OverflowStrategy::Fail => $this->failOverflow($incoming),
            OverflowStrategy::DropNewest => $this->dropNewest($incoming),
            OverflowStrategy::DropOldest => $this->dropOldestThenAppend($incoming),
            OverflowStrategy::DropLowPriority => $this->dropLowPriorityThenAppend($incoming),
            OverflowStrategy::BlockWithTimeout => $this->blockWithTimeoutThenAppend($incoming),
        };
    }

    /**
     * @param array{artifact: ExecutionArtifactInterface, enqueued: int, bytes: int, priority: int} $incoming
     */
    private function appendIncoming(array $incoming): void
    {
        if ($this->tail === PHP_INT_MAX) {
            $this->compact();
        }

        $this->buffer[$this->tail++] = $incoming;
        $this->estimatedBytes += $incoming[self::KEY_BYTES];
    }

    /**
     * @param array{artifact: ExecutionArtifactInterface, enqueued: int, bytes: int, priority: int} $incoming
     */
    private function failOverflow(array $incoming): never
    {
        $this->reportDrop($incoming[self::KEY_ATTRIBUTE]);

        throw new BufferOverflowException('Artifact buffer is full.');
    }

    /**
     * @param array{artifact: ExecutionArtifactInterface, enqueued: int, bytes: int, priority: int} $incoming
     */
    private function dropNewest(array $incoming): bool
    {
        $this->reportDrop($incoming[self::KEY_ATTRIBUTE]);

        return false;
    }

    /**
     * @param array{artifact: ExecutionArtifactInterface, enqueued: int, bytes: int, priority: int} $incoming
     */
    private function dropOldestThenAppend(array $incoming): bool
    {
        while (!$this->fits($incoming[self::KEY_BYTES])) {
            $this->dropOldest();
        }

        $this->appendIncoming($incoming);

        return true;
    }

    /**
     * @param array{artifact: ExecutionArtifactInterface, enqueued: int, bytes: int, priority: int} $incoming
     */
    private function dropLowPriorityThenAppend(array $incoming): bool
    {
        if ($incoming[self::KEY_PRIORITY] === self::PRIORITY_LOW) {
            $this->reportDrop($incoming[self::KEY_ATTRIBUTE]);

            return false;
        }

        while (!$this->fits($incoming[self::KEY_BYTES])) {
            $index = $this->oldestLowPriorityIndex();
            if ($index !== null) {
                $this->removeAt($index);
                continue;
            }

            $this->dropOldest();
        }

        $this->appendIncoming($incoming);

        return true;
    }

    /**
     * @param array{artifact: ExecutionArtifactInterface, enqueued: int, bytes: int, priority: int} $incoming
     */
    private function blockWithTimeoutThenAppend(array $incoming): bool
    {
        $deadline = $this->clock->monotonicNanoseconds()
            + self::BLOCK_BUDGET_MICROSECONDS * Duration::NANOS_PER_MICROSECOND;

        while (!$this->fits($incoming[self::KEY_BYTES]) && $this->clock->monotonicNanoseconds() < $deadline) {
            ($this->sleep)(self::SLEEP_QUANTUM_MICROSECONDS);
        }

        if (!$this->fits($incoming[self::KEY_BYTES])) {
            $this->reportDrop($incoming[self::KEY_ATTRIBUTE]);

            return false;
        }

        $this->appendIncoming($incoming);

        return true;
    }

    private function dropOldest(): void
    {
        if ($this->buffer !== []) {
            $item = $this->takeFirst();
            $this->reportDrop($item[self::KEY_ATTRIBUTE]);
        }
    }

    private function removeAt(int $index): void
    {
        $item = $this->takeAt($index);
        $this->reportDrop($item[self::KEY_ATTRIBUTE]);
    }

    /** @return array{artifact: ExecutionArtifactInterface, enqueued: int, bytes: int, priority: int} */
    private function takeFirst(): array
    {
        return $this->takeAt($this->head);
    }

    /** @return array{artifact: ExecutionArtifactInterface, enqueued: int, bytes: int, priority: int} */
    private function takeAt(int $index): array
    {
        $item = $this->buffer[$index];
        unset($this->buffer[$index]);
        $this->estimatedBytes -= $item[self::KEY_BYTES];

        if ($this->buffer === []) {
            $this->head = 0;
            $this->tail = 0;

            return $item;
        }

        $holes = $this->tail - count($this->buffer);
        if ($holes >= self::COMPACTION_HOLES && $holes >= count($this->buffer)) {
            $this->compact();

            return $item;
        }

        if ($index === $this->head) {
            do {
                ++$this->head;
            } while (!isset($this->buffer[$this->head]));
        }

        return $item;
    }

    private function compact(): void
    {
        $this->buffer = array_values($this->buffer);
        $this->head = 0;
        $this->tail = count($this->buffer);
    }

    private function oldestLowPriorityIndex(): ?int
    {
        return array_find_key($this->buffer, fn ($item): bool => $item[self::KEY_PRIORITY] === self::PRIORITY_LOW);

    }

    /**
     * Flushes up to `$limit` artifacts to the inner publisher.
     *
     * Sink faults from the inner publisher propagate to the caller unchanged:
     * when a `FailSafeArtifactPublisher` sits above (the default wiring), it
     * owns the failure policy; standalone use therefore surfaces sink faults
     * loudly rather than silently dropping them. Expired artifacts are dropped
     * and reported through the internal health reporter.
     *
     * @throws Throwable when the inner publisher throws
     */
    private function drain(int $limit): int
    {
        $flushed = 0;

        while ($this->buffer !== [] && $flushed < $limit) {
            $item = $this->takeFirst();

            /** @var int $enqueued */
            $enqueued = $item[self::KEY_ENQUEUED];

            if ($this->clock->nowSeconds() - $enqueued > $this->config->maxAgeSeconds) {
                $this->reportDrop($item[self::KEY_ATTRIBUTE]);

                continue;
            }

            $this->inner->publish($item[self::KEY_ATTRIBUTE]);
            $flushed++;
        }

        return $flushed;
    }

    private function observe(int $flushed, int $startedAtNanoseconds): void
    {
        if (!$this->observer instanceof BatchFlushObserverInterface) {
            return;
        }

        $durationMicroseconds = max(
            0,
            (int) (($this->clock->monotonicNanoseconds() - $startedAtNanoseconds) / Duration::NANOS_PER_MICROSECOND)
        );
        $this->observer->onFlush($flushed, $durationMicroseconds, count($this->buffer));
    }

    private function reportDrop(ExecutionArtifactInterface $artifact): void
    {
        $this->droppedCount++;
        if ($this->reportingDrop) {
            ++$this->reentrantDrops;

            return;
        }

        $this->reportingDrop = true;
        try {
            $this->health?->report(new BufferOverflowException('Artifact dropped by buffer overflow.'), $artifact);
        } finally {
            try {
                if ($this->reentrantDrops > 0) {
                    new FallbackErrorLogReporter()->report(
                        new BufferOverflowException('Artifacts dropped during buffer health reporting.'),
                        new RuntimeException('Reentrant buffer drops: ' . $this->reentrantDrops),
                    );
                }
            } catch (Throwable) {
                // A diagnostic failure must not replace the health reporter's exception.
                // @runit-allow-empty-catch
            } finally {
                $this->reentrantDrops = 0;
                $this->reportingDrop = false;
            }
        }
    }

    private function checkIntervalFlush(): void
    {
        $now = $this->clock->nowSeconds();
        if ($this->config->flushIntervalSeconds > 0
            && $now - $this->lastFlushEpoch >= $this->config->flushIntervalSeconds
        ) {
            $this->flush();
        }
    }
}
