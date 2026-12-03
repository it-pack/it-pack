<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

use ItPack\DisenchantItCommand\Command\Request\CommandName;
use JsonSerializable;

/**
 * A renderable command outcome. Implementations must preserve Result's report
 * invariants, including validated metadata, diagnostic entries and output format.
 * Console diagnostics must implement DiagnosticInterface and a non-null configuration
 * must implement ConfigurationExplanationInterface. The serialized report must agree with
 * the exposed properties and contain diagnostics under the diagnostics key.
 */
interface ResultInterface extends JsonSerializable
{
    public const int MAX_FINDINGS = 10000;

    public const int MAX_DIAGNOSTICS = 1000;

    public const int MAX_CHANGES = 1000;

    public CommandName $command { get; }

    public Status $status { get; }

    public bool $complete { get; }

    public string $outputFormat { get; }

    /** @var array<string, int> */
    public array $counts { get; }

    /** @var list<DiagnosticInterface> */
    public array $diagnostics { get; }

    /** @var list<FindingInterface> */
    public array $findings { get; }

    /** @var list<ChangeInterface> */
    public array $changes { get; }

    public ?ConfigurationExplanationInterface $configuration { get; }

    public VerificationStatus $verification { get; }

    public ApplicationStatus $application { get; }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array;
}
