<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;

/** Provisional v1 outcome. Counts are partial when complete is false. */
final readonly class Result implements ResultInterface, ConsoleReportLimitInterface
{
    use ReportMetadataValidation;

    private const int MAX_DIAGNOSTICS = 1000;

    private const int MAX_CHANGES = 1000;

    private const int MAX_COUNTS = 32;

    /**
     * @param array<string, int> $counts
     * @param list<DiagnosticInterface> $diagnostics
     * @param list<FindingInterface> $findings
     * @param list<ChangeInterface> $changes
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
    ) {
        if ($consoleReportMaxBytes < 1 || $consoleReportMaxBytes > ConsoleReportLimitInterface::MAX_BYTES) {
            throw new InvalidArgumentException('Invalid console report limit.');
        }
        if (!OutputFormat::isValid($outputFormat)) {
            throw new InvalidArgumentException('Invalid output format.');
        }
        self::validateDiagnostics($diagnostics);
        self::validateFindings($findings);
        self::validateChanges($changes);
        self::validateCounts($counts);
        self::validateSuccess($status, $complete, $diagnostics, $verification, $application);
    }

    /** @param array<mixed> $diagnostics */
    private static function validateDiagnostics(array $diagnostics): void
    {
        if (
            count($diagnostics) > self::MAX_DIAGNOSTICS
            || !array_is_list($diagnostics)
            || array_any($diagnostics, static fn (mixed $d): bool => !$d instanceof DiagnosticInterface)
        ) {
            throw new InvalidArgumentException('Diagnostics must be a list of at most 1000 entries.');
        }
    }

    /** @param array<mixed> $findings */
    private static function validateFindings(array $findings): void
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
    private static function validateChanges(array $changes): void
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
    private static function validateCounts(array $counts): void
    {
        if (count($counts) > self::MAX_COUNTS) {
            throw new InvalidArgumentException('Counts must contain at most 32 entries.');
        }
        foreach ($counts as $key => $count) {
            if (!self::isValidCount($key, $count)) {
                throw new InvalidArgumentException('Counts must be non-negative integers keyed by name.');
            }
        }
    }

    private static function isValidCount(mixed $key, mixed $count): bool
    {
        return is_string($key) && self::isSafeIdentifier($key) && is_int($count) && $count >= 0;
    }

    /** @param array<mixed> $diagnostics */
    private static function validateSuccess(
        Status $status,
        bool $complete,
        array $diagnostics,
        VerificationStatus $verification,
        ApplicationStatus $application,
    ): void {
        if (
            $status === Status::Success
            && (!$complete || $diagnostics !== [] || self::hasFailed($verification, $application))
        ) {
            throw new InvalidArgumentException('An incomplete or failed operation cannot succeed.');
        }
    }

    private static function hasFailed(VerificationStatus $verification, ApplicationStatus $application): bool
    {
        return $verification === VerificationStatus::Failed
            || $application === ApplicationStatus::Partial
            || $application === ApplicationStatus::Uncertain;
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

        return $result;
    }
}
