<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

use ItPack\DisenchantItCommand\Command\Request\CommandName;

interface ResultFactoryInterface
{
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
    ): ResultInterface;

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
        VerificationStatus $verification = VerificationStatus::NotAttempted,
        ApplicationStatus $application = ApplicationStatus::NotAttempted,
        array $findings = [],
        array $changes = [],
        ?ConfigurationExplanationInterface $configuration = null,
        array $appliedPaths = [],
        ?string $format = null,
    ): ResultInterface;
}
