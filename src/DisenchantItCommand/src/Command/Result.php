<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

use InvalidArgumentException;
use JsonSerializable;

/** Provisional v1 outcome. Counts are partial when complete is false. */
final readonly class Result implements ResultInterface, JsonSerializable
{
    use ReportMetadataValidation;

    /**
     * @param array<string, int> $counts
     * @param list<Diagnostic> $diagnostics
     * @param list<Finding> $findings
     * @param list<Change> $changes
     */
    public function __construct(
        public CommandName $command,
        public Status $status,
        public bool $complete,
        public array $counts = [],
        public array $diagnostics = [],
        public VerificationStatus $verification = VerificationStatus::NotAttempted,
        public ApplicationStatus $application = ApplicationStatus::NotAttempted,
        public array $findings = [],
        public array $changes = [],
        public ?ConfigurationExplanation $configuration = null,
        public string $outputFormat = 'json',
    ) {
        if (!in_array($outputFormat, ['text', 'json'], true)) {
            throw new InvalidArgumentException('Invalid output format.');
        }
        if (
            count($diagnostics) > 1000
            || !array_is_list($diagnostics)
            || array_any($diagnostics, static fn (mixed $d): bool => !$d instanceof Diagnostic)
        ) {
            throw new InvalidArgumentException('Diagnostics must be a list of at most 1000 entries.');
        }
        if (
            count($findings) > 10000
            || !array_is_list($findings)
            || array_any($findings, static fn (mixed $f): bool => !$f instanceof Finding)
        ) {
            throw new InvalidArgumentException('Findings must be a list of at most 10000 entries.');
        }
        if (
            count($changes) > 1000
            || !array_is_list($changes)
            || array_any($changes, static fn (mixed $c): bool => !$c instanceof Change)
        ) {
            throw new InvalidArgumentException('Changes must be a list of at most 1000 entries.');
        }
        if (count($counts) > 32) {
            throw new InvalidArgumentException('Counts must contain at most 32 entries.');
        }
        foreach ($counts as $key => $count) {
            if (
                !is_string($key)
                || !self::isSafeIdentifier($key)
                || !is_int($count)
                || $count < 0
            ) {
                throw new InvalidArgumentException('Counts must be non-negative integers keyed by name.');
            }
        }
        if (
            $status === Status::Success
            && (
                !$complete
                || $diagnostics !== []
                || $verification === VerificationStatus::Failed
                || $application === ApplicationStatus::Partial
                || $application === ApplicationStatus::Uncertain
            )
        ) {
            throw new InvalidArgumentException('An incomplete or failed operation cannot succeed.');
        }
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $result = [
            'version' => 1,
            'command' => $this->command->value,
            'status' => $this->status->value,
            'complete' => $this->complete,
            'counts' => $this->counts,
            'findings' => $this->findings,
            'changes' => $this->changes,
            'diagnostics' => $this->diagnostics,
            'verification' => $this->verification->value,
            'application' => $this->application->value,
        ];
        if ($this->configuration instanceof ConfigurationExplanation) {
            $result['configuration'] = $this->configuration;
        }

        return $result;
    }
}
