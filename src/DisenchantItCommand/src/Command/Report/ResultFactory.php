<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;

final class ResultFactory implements ResultFactoryInterface
{
    public function __construct(
        private readonly string $outputFormat,
        private readonly int $consoleReportMaxBytes = ConsoleReportLimitInterface::DEFAULT_BYTES,
    ) {
        if (!OutputFormat::isValid($outputFormat)) {
            throw new InvalidArgumentException('Invalid output format.');
        }
    }

    /**
     * @param array<string, int> $counts
     * @param list<DiagnosticInterface> $diagnostics
     * @param list<FindingInterface> $findings
     * @param list<ChangeInterface> $changes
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
    ): ResultInterface {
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
            $this->outputFormat,
            $this->consoleReportMaxBytes,
        );
    }

    /**
     * @param array<string, int> $counts
     * @param list<DiagnosticCode> $diagnostics
     * @param list<FindingInterface> $findings
     * @param list<ChangeInterface> $changes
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
        );
    }
}
