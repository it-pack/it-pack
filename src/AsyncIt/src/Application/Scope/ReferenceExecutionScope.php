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
        $this->throwException();
    }

    public function context(): never
    {
        $this->throwException();
    }

    public function activities(): never
    {
        $this->throwException();
    }

    public function measurements(): never
    {
        $this->throwException();
    }

    public function observations(): never
    {
        $this->throwException();
    }

    public function occurrences(): never
    {
        $this->throwException();
    }

    public function snapshots(): never
    {
        $this->throwException();
    }

    public function currentActivityId(): ?ActivityIdInterface
    {
        $this->throwException();
    }

    public function setCurrentActivityId(?ActivityIdInterface $currentActivityId): void
    {
        $this->throwException();
    }

    public function trackOpenActivity(ActivityInterface $activity): void
    {
        $this->throwException();
    }

    public function clearOpenActivity(ActivityIdInterface $activityId): void
    {
        $this->throwException();
    }

    public function openActivities(): array
    {
        $this->throwException();
    }

    public function runWithoutActivityContext(callable $operation): mixed
    {
        $this->throwException();
    }

    private function throwException(): never
    {
        throw new BadMethodCallException(self::MESSAGE);
    }
}
