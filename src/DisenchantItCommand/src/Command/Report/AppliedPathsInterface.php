<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

/**
 * A result that can report which relative paths a source-mutating run actually
 * wrote. Composed into Result so consumers that need the mutated set can detect
 * it without widening the base ResultInterface contract.
 */
interface AppliedPathsInterface
{
    /** @var list<string> */
    public array $appliedPaths { get; }
}
