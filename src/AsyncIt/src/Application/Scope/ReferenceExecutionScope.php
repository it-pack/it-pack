<?php

declare(strict_types=1);

namespace ItPack\AsyncIt\Application\Scope;

use BadMethodCallException;
use ItPack\RunIt\Contract\Application\ExecutionScopeInterface;
use ItPack\RunIt\Contract\Domain\ActivityIdInterface;
use ItPack\RunIt\Contract\Domain\ActivityInterface;

/**
 * Lightweight RunIt execution scope used by the reference runtime.
 *
 * The AsyncIt reference scheduler only needs a scope object whose *identity*
 * the {@see \ItPack\RunIt\Contract\Port\ContextStorageInterface} can track per
 * resume; it never invokes the scope's recorders. Real per-fiber scopes are
 * supplied by RunIt in Phase 3. Accessors therefore throw — they are not part
 * of the reference scheduling contract.
 *
 * @see https://w3id.org/itpack/runit#Execution
  * @api

  */
final readonly class ReferenceExecutionScope implements ExecutionScopeInterface
{
    private const string MESSAGE = 'ReferenceExecutionScope is a scheduling stand-in.';

    public function __construct(public string $discriminant)
    {
    }

    public function execution(): never
    {
        self::throwException();
    }

    public function context(): never
    {
        self::throwException();
    }

    public function activities(): never
    {
        self::throwException();
    }

    public function measurements(): never
    {
        self::throwException();
    }

    public function observations(): never
    {
        self::throwException();
    }

    public function occurrences(): never
    {
        self::throwException();
    }

    public function snapshots(): never
    {
        self::throwException();
    }

    public function currentActivityId(): ?ActivityIdInterface
    {
        self::throwException();
    }

    public function setCurrentActivityId(?ActivityIdInterface $currentActivityId): void
    {
        self::throwException();
    }

    public function trackOpenActivity(ActivityInterface $activity): void
    {
        self::throwException();
    }

    public function clearOpenActivity(ActivityIdInterface $activityId): void
    {
        self::throwException();
    }

    public function openActivities(): array
    {
        self::throwException();
    }

    public function runWithoutActivityContext(callable $operation): mixed
    {
        self::throwException();
    }

    private static function throwException(): void
    {
        throw new BadMethodCallException(self::MESSAGE);
    }
}
