<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use Closure;
use InvalidArgumentException;
use ItPack\DisenchantIt\Contract\Reporting\ExecutionRecorderInterface;
use ItPack\DisenchantIt\ValueObject\Execution\DisenchantOccurrence;
use ItPack\DisenchantIt\ValueObject\Execution\ExecutionArtifactInterface;
use Throwable;

/**
 * Per-detector, count-only, best-effort recorder boundary.
 *
 * Truncation (delivery-limit overflow), delivery failures, and reentrant
 * deliveries are reported through the health callback / error_log fallback
 * only. They do not change the scan result, the report, or the exit code.
 * Recording is best-effort telemetry and is not part of the scan result.
 */
final class DetectionRecorder implements ExecutionRecorderInterface
{
    private bool $reportingHealth = false;

    private bool $delivering = false;

    private int $attempts = 0;

    private bool $truncationReported = false;

    private bool $failureReported = false;

    /**
     * @param ?Closure(string): void $health
     * @param ?Closure(string): bool $deliveryGuard
     */
    public function __construct(
        private readonly ExecutionRecorderInterface $delegate,
        private readonly int $limit,
        private readonly ?Closure $health = null,
        private readonly ?Closure $deliveryGuard = null,
    ) {
        if ($limit < 1 || $limit > 100000) {
            throw new InvalidArgumentException('Invalid recorder delivery limit.');
        }
    }

    /** @noinspection ForgottenDebugOutputInspection */
    public static function fallback(string $code): void
    {
        try {
            @error_log('DisenchantIt recorder health: ' . $code);
        } catch (Throwable) {
            // Last-resort sink: health reporting must never replace the scan
            // result, and no independent reporting path remains here.
            // @runit-allow-empty-catch
        }
    }

    public function record(ExecutionArtifactInterface $artifact): void
    {
        if (!$artifact instanceof DisenchantOccurrence || !$this->isRecordableOccurrence($artifact)) {
            return;
        }
        if ($this->attempts >= $this->limit) {
            $this->reportTruncation();

            return;
        }

        if (!$this->enterDelivery()) {
            $this->reportReentrant();

            return;
        }
        $this->deliver($artifact);
    }

    private function isRecordableOccurrence(DisenchantOccurrence $artifact): bool
    {
        return $artifact->name === 'disenchant.it.magic_value.detected.v1'
            && isset($artifact->payload['count'])
            && is_int($artifact->payload['count'])
            && $artifact->payload['count'] >= 0;
    }

    private function reportTruncation(): void
    {
        if ($this->truncationReported) {
            return;
        }
        $this->truncationReported = true;
        $this->report('recording_truncated');
    }

    private function reportReentrant(): void
    {
        if ($this->deliveryGuard instanceof Closure && ($this->deliveryGuard)('notice')) {
            $this->report('recording_reentrant');
        }
    }

    private function deliver(DisenchantOccurrence $artifact): void
    {
        ++$this->attempts;
        $this->delivering = true;
        try {
            $this->delegate->record(new DisenchantOccurrence(
                $artifact->name,
                ['count' => $artifact->payload['count']],
            ));
        } catch (Throwable) {
            $this->reportDeliveryFailure();
        } finally {
            $this->leaveDelivery();
        }
    }

    private function reportDeliveryFailure(): void
    {
        if ($this->failureReported) {
            return;
        }
        $this->failureReported = true;
        $this->report('recording_delivery_failed');
    }

    private function leaveDelivery(): void
    {
        $this->delivering = false;
        if ($this->deliveryGuard instanceof Closure) {
            ($this->deliveryGuard)('leave');
        }
    }

    private function enterDelivery(): bool
    {
        if ($this->delivering) {
            return false;
        }

        return !$this->deliveryGuard instanceof Closure || ($this->deliveryGuard)('enter');
    }

    private function report(string $code): void
    {
        if ($this->reportingHealth) {
            self::fallback($code);
            return;
        }
        $this->reportingHealth = true;
        try {
            if (!$this->health instanceof Closure) {
                self::fallback($code);

                return;
            }
            ($this->health)($code);
        } catch (Throwable) {
            self::fallback($code);
        } finally {
            $this->reportingHealth = false;
        }
    }
}
