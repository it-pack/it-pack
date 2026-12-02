<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;

interface ResultFactoryInterface
{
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
        string $outputFormat = OutputFormat::DEFAULT,
    ): ResultInterface;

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
        VerificationStatus $verification = VerificationStatus::NotAttempted,
        ApplicationStatus $application = ApplicationStatus::NotAttempted,
        array $findings = [],
        array $changes = [],
        ?ConfigurationExplanationInterface $configuration = null,
        string $outputFormat = OutputFormat::DEFAULT,
    ): ResultInterface;
}
