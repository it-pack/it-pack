<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;

/** Provisional v1 outcome. Counts are partial when complete is false. */
final readonly class Result implements ResultInterface, ConsoleReportLimitInterface, AppliedPathsInterface
{
    use ReportMetadataValidation;

    private const int MAX_COUNTS = 32;

    /**
     * @param array<string, int> $counts
     * @param list<DiagnosticInterface> $diagnostics
     * @param list<FindingInterface> $findings
     * @param list<ChangeInterface> $changes
     * @param list<string> $appliedPaths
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
        public ?ConfigurationExplanationInterface $configuration = null,
        public string $outputFormat = OutputFormat::DEFAULT,
        public int $consoleReportMaxBytes = ConsoleReportLimitInterface::DEFAULT_BYTES,
        public array $appliedPaths = [],
    ) {
        if ($consoleReportMaxBytes < 1 || $consoleReportMaxBytes > ConsoleReportLimitInterface::MAX_BYTES) {
            throw new InvalidArgumentException('Invalid console report limit.');
        }
        if (!OutputFormat::isValid($outputFormat)) {
            throw new InvalidArgumentException('Invalid output format.');
        }
        $this->validateDiagnostics($diagnostics);
        $this->validateFindings($findings);
        $this->validateChanges($changes);
        $this->validateCounts($counts);
        $this->validateAppliedPaths($appliedPaths);
        $this->validateSuccess($status, $complete, $diagnostics, $verification, $application);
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
        if ($this->configuration instanceof ConfigurationExplanationInterface) {
            $result['configuration'] = $this->configuration;
        }
        if ($this->appliedPaths !== []) {
            $result['appliedPaths'] = $this->appliedPaths;
        }

        return $result;
    }

    /** @param array<mixed> $diagnostics */
    private function validateDiagnostics(array $diagnostics): void
    {
        if (
            count($diagnostics) > ResultInterface::MAX_DIAGNOSTICS
            || !array_is_list($diagnostics)
            || array_any($diagnostics, static fn (mixed $d): bool => !$d instanceof DiagnosticInterface)
        ) {
            throw new InvalidArgumentException('Diagnostics must be a list of at most 1000 entries.');
        }
    }

    /** @param array<mixed> $findings */
    private function validateFindings(array $findings): void
    {
        if (
            count($findings) > self::MAX_FINDINGS
            || !array_is_list($findings)
            || array_any($findings, static fn (mixed $f): bool => !$f instanceof FindingInterface)
        ) {
            throw new InvalidArgumentException('Findings must be a list of at most 10000 entries.');
        }
    }

    /** @param array<mixed> $changes */
    private function validateChanges(array $changes): void
    {
        if (
            count($changes) > self::MAX_CHANGES
            || !array_is_list($changes)
            || array_any($changes, static fn (mixed $c): bool => !$c instanceof ChangeInterface)
        ) {
            throw new InvalidArgumentException('Changes must be a list of at most 1000 entries.');
        }
    }

    /** @param array<mixed> $counts */
    private function validateCounts(array $counts): void
    {
        if (count($counts) > self::MAX_COUNTS) {
            throw new InvalidArgumentException('Counts must contain at most 32 entries.');
        }
        foreach ($counts as $key => $count) {
            if (!$this->isValidCount($key, $count)) {
                throw new InvalidArgumentException('Counts must be non-negative integers keyed by name.');
            }
        }
    }

    /** @param array<mixed> $appliedPaths */
    private function validateAppliedPaths(array $appliedPaths): void
    {
        if (
            !array_is_list($appliedPaths)
            || array_any($appliedPaths, static fn (mixed $p): bool => !is_string($p) || !self::isSafePath($p))
        ) {
            throw new InvalidArgumentException('Applied paths must be a list of relative paths.');
        }
    }

    private function isValidCount(mixed $key, mixed $count): bool
    {
        return is_string($key) && self::isSafeIdentifier($key) && is_int($count) && $count >= 0;
    }

    /** @param array<mixed> $diagnostics */
    private function validateSuccess(
        Status $status,
        bool $complete,
        array $diagnostics,
        VerificationStatus $verification,
        ApplicationStatus $application,
    ): void {
        if (
            $status === Status::Success
            && (!$complete || $diagnostics !== [] || $this->hasFailed($verification, $application))
        ) {
            throw new InvalidArgumentException('An incomplete or failed operation cannot succeed.');
        }
    }

    private function hasFailed(VerificationStatus $verification, ApplicationStatus $application): bool
    {
        return $verification === VerificationStatus::Failed
            || $application === ApplicationStatus::Partial
            || $application === ApplicationStatus::Uncertain;
    }
}
