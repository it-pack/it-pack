<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use InvalidArgumentException;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScopeInterface;
use ItPack\DisenchantItCommand\Command\Report\ApplicationStatus;
use ItPack\DisenchantItCommand\Command\Report\Change;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Report\VerificationStatus;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use Throwable;
use ValueError;

final class FixUseCase implements UseCaseInterface
{
    use SourceUseCaseSupport;

    private const CommandName COMMAND = CommandName::Fix;

    public function __invoke(RequestInterface $request): ResultInterface
    {
        $this->validateRequest($request);
        $resolved = $this->resolveConfiguration($request);
        if ($resolved instanceof ResultInterface) {
            return $resolved;
        }
        [$configuration, $scope, $minimum, $verifySyntax] = $resolved;
        $sources = $this->readSources($request, $configuration);
        if ($sources instanceof ResultInterface) {
            return $sources;
        }

        $registry = $this->readRegistry($configuration, $sources);
        if ($registry instanceof ResultInterface) {
            return $registry;
        }
        return $this->planAndApply(
            $sources,
            $scope,
            $minimum,
            $verifySyntax,
            $request->dryRun === true,
            $registry,
            $configuration['values'],
        );
    }

    private function validateRequest(RequestInterface $request): void
    {
        if ($request->command !== self::COMMAND) {
            throw new ValueError('Unsupported fix command.');
        }
    }

    /**
     * Compute every proposed output, verify it, then either report (dry-run) or
     * apply each file with a guarded, same-filesystem atomic replacement.
     * Uses a two-phase commit: write all files to a temporary directory first,
     * then atomically move them to their destinations. If any write fails,
     * all temporary files are cleaned up and no originals are modified.
     *
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     * @param array<string, mixed> $values
     */
    private function planAndApply(
        array $sources,
        DisenchantScopeInterface $scope,
        int $minimum,
        mixed $verifySyntax,
        bool $dryRun,
        ?array $registry,
        array $values,
    ): ResultInterface {
        $planned = $this->planSources($sources, $scope, $minimum, $registry, $values);
        if ($planned instanceof ResultInterface) {
            return $planned;
        }
        if ($this->exceedsChangeLimit($planned)) {
            return $this->failure(Status::Failed, DiagnosticCode::PlanLimit);
        }
        $sources = $this->includeRegistrySnapshot($sources, $registry);
        return $this->verifyAndApply($planned, $verifySyntax, $dryRun, $sources, $registry);
    }

    /** @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     *  @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     *  @return array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}>
     */
    private function includeRegistrySnapshot(array $sources, ?array $registry): array
    {
        if ($registry !== null && $registry['snapshot'] !== null) {
            $sources[$registry['path']] = $registry['snapshot'];
        }
        return $sources;
    }

    /**
     * @param array{changes: list<Change>, files: int, proposed: array<string, string>} $planned
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     */
    private function verifyAndApply(
        array $planned,
        mixed $verifySyntax,
        bool $dryRun,
        array $sources,
        ?array $registry,
    ): ResultInterface {
        $verification = $this->verifyProposed($planned['proposed'], (bool) $verifySyntax);
        if ($verification instanceof ResultInterface) {
            return $verification;
        }
        if ($verification === VerificationStatus::Failed) {
            return $this->verifyFailure($planned, $verification);
        }
        if ($dryRun) {
            return $this->buildResult(Status::Success, $planned, $verification, 0, ApplicationStatus::NotAttempted);
        }
        return $this->applyPlan($sources, $planned, $verification, $registry);
    }

    /**
     * @param array{changes: list<Change>, files: int, proposed: array<string, string>} $planned
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     */
    private function applyPlan(
        array $sources,
        array $planned,
        VerificationStatus $verification,
        ?array $registry,
    ): ResultInterface {
        $outcome = $this->applyProposedTwoPhase($sources, $planned['proposed'], $registry);
        if ($outcome['failure'] === null) {
            return $this->buildResult(
                Status::Success,
                $planned,
                $verification,
                count($outcome['applied']),
                ApplicationStatus::Complete,
            );
        }

        return $this->partialResult($planned, $verification, $outcome);
    }

    /**
     * Two-phase commit: write all files to temporary locations, then atomically move them.
     *
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array<string, string> $proposed
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     * @return array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool}
     */
    private function applyProposedTwoPhase(
        array $sources,
        array $proposed,
        ?array $registry,
    ): array {
        if (!$this->inventorySourcesUnchanged()) {
            return $this->outcome([], DiagnosticCode::ApplyCheckFailed, false);
        }
        $failure = $this->destinationsUnchanged($sources, $proposed);
        if ($failure !== null) {
            return $this->outcome([], $failure, $failure === DiagnosticCode::Interrupted);
        }
        return $this->applyDestinationsTwoPhase($sources, $proposed, $registry);
    }

    /**
     * Phase 1: Write all proposed content to temporary files in a staging directory.
     *
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array<string, string> $proposed
     * @param string $stagingDir
     * @return array<string, string> tempFiles
     */
    private function writeProposedToStaging(array $sources, array $proposed, string $stagingDir): array
    {
        $tempFiles = [];
        foreach ($proposed as $relativePath => $rewritten) {
            if ($this->interrupted()) {
                throw new \RuntimeException('Interrupted');
            }
            $tempPath = $stagingDir . '/' . str_replace('/', '_', $relativePath);
            $tempDir = dirname($tempPath);
            if (!is_dir($tempDir)) {
                @mkdir($tempDir, 0o700, true);
            }
            if (@file_put_contents($tempPath, $rewritten) !== strlen($rewritten)) {
                throw new \RuntimeException('Write failed');
            }
            $sourceMode = $sources[$relativePath]['mode'] ?? 0o644;
            if (!@chmod($tempPath, $sourceMode & 0o7777)) {
                throw new \RuntimeException('Chmod failed');
            }
            $tempFiles[$relativePath] = $tempPath;
        }
        return $tempFiles;
    }

    /**
     * Move a single staged file to its destination with validation.
     *
     * @param string $relativePath
     * @param string $tempPath
     * @param string $target
     * @param array{content: string, fingerprint: string, device: int, inode: int, mode: int}|null $source
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     * @param string $rewritten
     * @return ?DiagnosticCode null on success, failure code on error
     */
    private function moveSingleStagedFile(
        string $relativePath,
        string $tempPath,
        string $target,
        ?array $source,
        ?array $registry,
        string $rewritten,
    ): ?DiagnosticCode {
        // Revalidate source before move
        if ($source !== null) {
            try {
                $this->reader->assertUnchanged($relativePath, $source, $this->limits->maxFileBytes);
            } catch (Throwable) {
                return DiagnosticCode::ApplyCheckFailed;
            }
        }

        // Ensure target directory exists
        $targetDir = dirname($target);
        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0o755, true);
        }

        if (!@rename($tempPath, $target)) {
            return DiagnosticCode::ApplyRenameFailed;
        }

        // Capture registry if this is the registry file
        if (!$this->captureWrittenRegistry($registry, $relativePath, $rewritten)) {
            return DiagnosticCode::ApplyCheckFailed;
        }

        return null;
    }

    /**
     * Phase 2: Atomically move all temporary files to their destinations.
     *
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array<string, string> $proposed
     * @param array<string, string> $tempFiles
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     * @return array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool}
     */
    private function moveStagingToDestinations(
        array $sources,
        array $proposed,
        array $tempFiles,
        ?array $registry,
    ): array {
        $applied = [];
        foreach ($proposed as $relativePath => $rewritten) {
            if ($this->interrupted()) {
                return $this->outcome($applied, DiagnosticCode::Interrupted, true);
            }
            $target = rtrim($this->root, '/') . '/' . $relativePath;
            $tempPath = $tempFiles[$relativePath];
            $source = $sources[$relativePath] ?? null;

            $failure = $this->moveSingleStagedFile($relativePath, $tempPath, $target, $source, $registry, $rewritten);
            if ($failure !== null) {
                return $this->outcome($applied, $failure, false);
            }
            $applied[$relativePath] = true;
        }
        return $this->outcome($applied, null, false);
    }

    /**
     * Execute the two-phase commit with proper cleanup on failure.
     *
     * @param string $stagingDir
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array<string, string> $proposed
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     * @return array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool}
     */
    private function executeTwoPhaseCommit(
        string $stagingDir,
        array $sources,
        array $proposed,
        ?array $registry,
    ): array {
        try {
            $tempFiles = $this->writeProposedToStaging($sources, $proposed, $stagingDir);
            $result = $this->moveStagingToDestinations($sources, $proposed, $tempFiles, $registry);
            @rmdir($stagingDir);
            return $result;
        } catch (\RuntimeException $e) {
            $this->removeDirectoryRecursive($stagingDir);
            $failure = match ($e->getMessage()) {
                'Interrupted' => DiagnosticCode::Interrupted,
                'Write failed' => DiagnosticCode::ApplyWriteFailed,
                'Chmod failed' => DiagnosticCode::ApplyModeFailed,
                default => DiagnosticCode::ApplyTempFailed,
            };
            return $this->outcome([], $failure, $e->getMessage() === 'Interrupted');
        } catch (Throwable) {
            $this->removeDirectoryRecursive($stagingDir);
            return $this->outcome([], DiagnosticCode::ApplyTempFailed, false);
        }
    }

    /**
     * Phase 1: Write all proposed content to temporary files in a staging directory.
     * Phase 2: Atomically move all temporary files to their destinations.
     *
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array<string, string> $proposed
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     * @return array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool}
     */
    private function applyDestinationsTwoPhase(array $sources, array $proposed, ?array $registry): array
    {
        $stagingDir = rtrim($this->root, '/') . '/.disenchant-staging-' . bin2hex(random_bytes(8));
        if (!@mkdir($stagingDir, 0o700, true)) {
            return $this->outcome([], DiagnosticCode::ApplyTempFailed, false);
        }
        return $this->executeTwoPhaseCommit($stagingDir, $sources, $proposed, $registry);
    }

    /** @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry */
    private function captureWrittenRegistry(?array &$registry, string $path, string $bytes): bool
    {
        if ($registry === null || $path !== $registry['path']) {
            return true;
        }
        $registry['snapshot'] = $this->writtenRegistrySnapshot($path, $bytes);
        return $registry['snapshot'] !== null;
    }

    /**
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array<string, string> $proposed
     */
    private function destinationsUnchanged(array $sources, array $proposed): ?DiagnosticCode
    {
        foreach ($proposed as $path => $_) {
            if ($this->interrupted()) {
                return DiagnosticCode::Interrupted;
            }
            if (!$this->destinationUnchanged($path, $sources)) {
                return $this->preflightFailure();
            }
        }
        return null;
    }

    private function preflightFailure(): DiagnosticCode
    {
        return $this->interrupted() ? DiagnosticCode::Interrupted : DiagnosticCode::ApplyCheckFailed;
    }

    /** @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources */
    private function destinationUnchanged(string $path, array $sources): bool
    {
        try {
            if (!isset($sources[$path])) {
                return $this->safeMissingRegistry($path);
            }
            $this->reader->assertUnchanged($path, $sources[$path], $this->limits->maxFileBytes);
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array{content: string, fingerprint: string, device: int, inode: int, mode: int}|null */
    private function writtenRegistrySnapshot(string $path, string $bytes): ?array
    {
        try {
            $snapshots = $this->reader->read([$path], $this->limits->maxFileBytes, $this->limits->maxFileBytes);
            $snapshot = $snapshots[$path];
            return $snapshot['content'] === $bytes ? $snapshot : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, true> $applied
     * @return array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool}
     */
    private function outcome(array $applied, ?DiagnosticCode $failure, bool $interrupted): array
    {
        return ['applied' => array_keys($applied), 'failure' => $failure, 'interrupted' => $interrupted];
    }

    /**
     * @param array{changes: list<Change>, files: int, proposed: array<string, string>} $planned
     */
    private function buildResult(
        Status $status,
        array $planned,
        VerificationStatus $verification,
        int $applied,
        ApplicationStatus $application,
    ): ResultInterface {
        try {
            return $this->resultFactory->build(
                self::COMMAND,
                $status,
                true,
                counts: [
                    'files' => $planned['files'],
                    'changes' => count($planned['changes']),
                    'applied' => $applied,
                ],
                verification: $verification,
                application: $application,
                changes: $planned['changes'],
            );
        } catch (InvalidArgumentException) {
            return $this->failure(Status::Failed, DiagnosticCode::PlanLimit);
        }
    }

    /**
     * @param array{changes: list<Change>, files: int, proposed: array<string, string>} $planned
     * @param array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool} $outcome
     */
    private function partialResult(
        array $planned,
        VerificationStatus $verification,
        array $outcome,
    ): ResultInterface {
        $status = $outcome['interrupted'] ? Status::Interrupted : Status::Failed;
        $application = $outcome['applied'] === []
            ? ApplicationStatus::NotAttempted
            : ApplicationStatus::Partial;

        return $this->resultFactory->withDiagnosticCodes(
            self::COMMAND,
            $status,
            false,
            counts: [
                'files' => $planned['files'],
                'changes' => count($planned['changes']),
                'applied' => count($outcome['applied']),
            ],
            diagnostics: $this->partialDiagnostics($outcome),
            verification: $verification,
            application: $application,
            changes: $planned['changes'],
            appliedPaths: $outcome['applied'],
        );
    }

    /**
     * @param array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool} $outcome
     * @return list<DiagnosticCode>
     */
    private function partialDiagnostics(array $outcome): array
    {
        if ($outcome['interrupted']) {
            return [DiagnosticCode::Interrupted];
        }

        return [DiagnosticCode::ApplyFailed, $outcome['failure'] ?? DiagnosticCode::Internal];
    }

    private function removeDirectoryRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            if (is_dir($path)) {
                $this->removeDirectoryRecursive($path);
                continue;
            }
            @unlink($path);
        }
        @rmdir($dir);
    }

    /**
     * @param array{changes: list<Change>, files: int, proposed: array<string, string>} $planned
     */
    private function verifyFailure(array $planned, VerificationStatus $verification): ResultInterface
    {
        return $this->resultFactory->withDiagnosticCodes(
            self::COMMAND,
            Status::Failed,
            false,
            counts: ['files' => $planned['files'], 'changes' => count($planned['changes']), 'applied' => 0],
            diagnostics: [DiagnosticCode::VerifyFailed],
            verification: $verification,
            changes: $planned['changes'],
        );
    }
}
