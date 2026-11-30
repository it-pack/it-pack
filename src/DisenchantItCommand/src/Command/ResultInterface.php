<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

use JsonSerializable;

/**
 * A renderable command outcome. Implementations must preserve Result's report
 * invariants, including validated metadata, diagnostic entries and output format.
 * Console diagnostics must be Diagnostic values and a non-null configuration
 * must be a ConfigurationExplanation. The serialized report must agree with
 * the exposed properties and contain diagnostics under the diagnostics key.
 */
interface ResultInterface extends JsonSerializable
{
    public CommandName $command { get; }

    public Status $status { get; }

    public string $outputFormat { get; }

    /** @var array<string, int> */
    public array $counts { get; }

    /** @var list<JsonSerializable> */
    public array $diagnostics { get; }

    /** @var list<JsonSerializable> */
    public array $findings { get; }

    /** @var list<JsonSerializable> */
    public array $changes { get; }

    public ?JsonSerializable $configuration { get; }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array;
}
