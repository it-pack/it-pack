<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;

final readonly class ResultFactory implements ResultFactoryInterface
{
    public function __construct(
        private string $outputFormat,
        private int $consoleReportMaxBytes = ConsoleReportLimitInterface::DEFAULT_BYTES,
        private int $maxDiagnostics = ResultInterface::MAX_DIAGNOSTICS,
    ) {
        if (!OutputFormat::isValid($outputFormat)) {
            throw new InvalidArgumentException('Invalid output format.');
        }
        if ($maxDiagnostics < 1 || $maxDiagnostics > ResultInterface::MAX_DIAGNOSTICS) {
            throw new InvalidArgumentException('Invalid diagnostic limit.');
        }
    }

    /**
     * @param array<string, int> $counts
     * @param list<DiagnosticInterface> $diagnostics
     * @param list<FindingInterface> $findings
     * @param list<ChangeInterface> $changes
     * @param list<string> $appliedPaths
     */
    public function build(
        CommandName $command,
        Status $status,
        bool $complete,
        array $counts = [],
        array $diagnostics = [],
        VerificationStatus $verification = VerificationStatus::NotAttempted,
        ApplicationStatus $application = ApplicationStatus::NotAttempted,
        array $findings = [],
        array $changes = [],
        ?ConfigurationExplanationInterface $configuration = null,
        array $appliedPaths = [],
        ?string $format = null,
    ): ResultInterface {
        if (count($diagnostics) > $this->maxDiagnostics) {
            return $this->withDiagnosticCodes(
                $command,
                $status,
                false,
                counts: $counts,
                diagnostics: [DiagnosticCode::ReportLimit],
                verification: $verification,
                application: $application,
                changes: $changes,
                appliedPaths: $appliedPaths,
                format: $format,
            );
        }

        return new Result(
            $command,
            $status,
            $complete,
            $counts,
            $diagnostics,
            $verification,
            $application,
            $findings,
            $changes,
            $configuration,
            $format ?? $this->outputFormat,
            $this->consoleReportMaxBytes,
            $appliedPaths,
        );
    }

    /**
     * @param array<string, int> $counts
     * @param list<DiagnosticCode> $diagnostics
     * @param list<FindingInterface> $findings
     * @param list<ChangeInterface> $changes
     * @param list<string> $appliedPaths
     */
    public function withDiagnosticCodes(
        CommandName $command,
        Status $status,
        bool $complete,
        array $counts = [],
        array $diagnostics = [],
        VerificationStatus $verification =
        VerificationStatus::NotAttempted,
        ApplicationStatus $application = ApplicationStatus::NotAttempted,
        array $findings = [],
        array $changes = [],
        ?ConfigurationExplanationInterface $configuration = null,
        array $appliedPaths = [],
        ?string $format = null,
    ): ResultInterface {
        return $this->build(
            $command,
            $status,
            $complete,
            $counts,
            array_map(
                static fn (DiagnosticCode $code): Diagnostic => new Diagnostic($code),
                $diagnostics,
            ),
            $verification,
            $application,
            $findings,
            $changes,
            $configuration,
            $appliedPaths,
            $format ?? $this->outputFormat,
        );
    }
}
