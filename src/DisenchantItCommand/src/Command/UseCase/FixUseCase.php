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
use RuntimeException;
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
     * Uses a stage-then-publish approach: write all files to temporary locations
     * on their destination filesystems first, then atomically move them into place.
     * If any write fails, all temporary files are cleaned up and no originals are
     * modified. A publication failure does not roll back earlier destination moves.
     *
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}, applied?: bool}|null $registry
     * @param array<string, mixed> $values
     */
    private function planAndApply(
        array $sources,
        DisenchantScopeInterface $scope,
        int $minimum,
        mixed $verifySyntax,
        bool $dryRun,
        ?array &$registry,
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
     *  @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}, applied?: bool}|null $registry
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
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}, applied?: bool}|null $registry
     */
    private function verifyAndApply(
        array $planned,
        mixed $verifySyntax,
        bool $dryRun,
        array $sources,
        ?array &$registry,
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
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}, applied?: bool}|null $registry
     */
    private function applyPlan(
        array $sources,
        array $planned,
        VerificationStatus $verification,
        ?array &$registry,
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
     * Stage and publish: write temp files on destination filesystems, then move into place.
     *
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array<string, string> $proposed
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}, applied?: bool}|null $registry
     * @return array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool}
     */
    private function applyProposedTwoPhase(
        array $sources,
        array $proposed,
        ?array &$registry,
    ): array {
        if (!$this->inventorySourcesUnchanged()) {
            return $this->outcome([], DiagnosticCode::ApplyCheckFailed, false);
        }
        $applied = [];

        // Validate registry BEFORE any file moves (atomic pre-validation)
        $registryValidation = $this->validateRegistryIfNeeded($applied, $registry);
        if ($registryValidation !== null) {
            return $registryValidation;
        }

        $failure = $this->destinationsUnchanged($sources, $proposed);
        if ($failure instanceof DiagnosticCode) {
            return $this->outcome([], $failure, $failure === DiagnosticCode::Interrupted);
        }

        if (!$this->proposedRegistryUnchanged($registry, $proposed)) {
            return $this->outcome([], DiagnosticCode::ApplyCheckFailed, false);
        }

        return $this->applyDestinationsTwoPhase($sources, $proposed, $registry);
    }

    /**
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     * @param array<string, string> $proposed
     */
    private function proposedRegistryUnchanged(?array $registry, array $proposed): bool
    {
        return $registry === null || !isset($proposed[$registry['path']]) || $this->validateProposedRegistry($registry);
    }

    /**
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}} $registry
     */
    private function validateProposedRegistry(array $registry): bool
    {
        // Only validate existing registries (snapshot !== null)
        if ($registry['snapshot'] === null) {
            return true;
        }
        // Existing registry: ensure it hasn't changed since we read it
        try {
            $this->reader->assertUnchanged($registry['path'], $registry['snapshot'], $this->limits->maxFileBytes);
        } catch (Throwable) {
            return false;
        }
        return true;
    }

    /**
     * Phase 1: Write all proposed content to temporary files on their destination filesystems.
     * Records each temp path before writing so partial files are cleaned up on failure.
     *
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array<string, string> $proposed
     * @param array<string, string> $tempFiles output map, populated before each write
     */
    private function writeProposedToStaging(
        array $sources,
        array $proposed,
        array &$tempFiles,
    ): void {
        foreach ($proposed as $relativePath => $rewritten) {
            if ($this->interrupted()) {
                throw new RuntimeException('Interrupted');
            }
            $tempFiles[$relativePath] = $this->writeSingleProposedFile(
                $sources,
                $relativePath,
                $rewritten,
                $tempFiles,
            );
        }
    }

    /**
     * Write a single proposed file to a temporary location on the destination filesystem.
     * Records the temp path in $tempFiles before writing so it can be cleaned up if the write fails.
     *
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array<string, string> $tempFiles output map, updated before write
     * @return string temp file path
     */
    private function writeSingleProposedFile(
        array $sources,
        string $relativePath,
        string $rewritten,
        array &$tempFiles,
    ): string {
        $target = rtrim($this->root, '/') . '/' . $relativePath;
        $targetDir = dirname($target);
        // Use a unique filename in the target directory to ensure same-filesystem rename
        $uniqueName = '.disenchant-tmp-' . bin2hex(random_bytes(8)) . '.php';
        $tempPath = $targetDir . '/' . $uniqueName;
        // Record the temp path before any write attempt so cleanup can find it
        $tempFiles[$relativePath] = $tempPath;
        $this->ensureDirectoryExists($targetDir, 0o755);
        // Create file with restrictive permissions first, then apply source mode
        $oldUmask = umask(0o077);
        try {
            $this->writeFile($tempPath, $rewritten);
        } finally {
            umask($oldUmask);
        }
        $sourceMode = $sources[$relativePath]['mode'] ?? (0o666 & ~umask());
        $this->chmodFile($tempPath, $sourceMode & 0o7777);
        return $tempPath;
    }

    private function ensureDirectoryExists(string $dir, int $mode): void
    {
        if (!is_dir($dir)) {
            @mkdir($dir, $mode, true);
        }
    }

    private function writeFile(string $path, string $content): void
    {
        if (@file_put_contents($path, $content) !== strlen($content)) {
            throw new RuntimeException('Write failed');
        }
    }

    private function chmodFile(string $path, int $mode): void
    {
        if (!@chmod($path, $mode)) {
            throw new RuntimeException('Chmod failed');
        }
    }

    /**
     * Move a single staged file to its destination with validation.
     *
     * @param array{content: string, fingerprint: string, device: int, inode: int, mode: int}|null $source
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     * @return ?DiagnosticCode null on success, failure code on error
     */
    private function moveSingleStagedFile(
        string $relativePath,
        string $tempPath,
        string $target,
        ?array $source,
        ?array $registry,
        bool $registryWasAbsent = false,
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
        $this->ensureDirectoryExists(dirname($target), 0o755);

        // Handle registry publication when registry was absent at preflight
        if ($this->isRegistryFile($registry, $registryWasAbsent, $relativePath)) {
            return $this->moveRegistryFile($tempPath, $target, $relativePath);
        }

        return $this->moveRegularFile($tempPath, $target);
    }

    /**
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     */
    private function isRegistryFile(?array $registry, bool $registryWasAbsent, string $relativePath): bool
    {
        return $registry !== null && $registryWasAbsent && $relativePath === $registry['path'];
    }

    private function moveRegistryFile(string $tempPath, string $target, string $relativePath): ?DiagnosticCode
    {
        // Revalidate parent path as safeMissingRegistry does
        if (!$this->safeMissingRegistry($relativePath)) {
            return DiagnosticCode::ApplyCheckFailed;
        }
        // Use rename after confirming target does not exist (equivalent to link() failure-if-exists)
        if (file_exists($target)) {
            return DiagnosticCode::ApplyRenameFailed;
        }
        return $this->moveRegularFile($tempPath, $target);
    }

    private function moveRegularFile(string $tempPath, string $target): ?DiagnosticCode
    {
        if (!@rename($tempPath, $target)) {
            return DiagnosticCode::ApplyRenameFailed;
        }
        return null;
    }

    /**
     * Capture registry after successful rename and validate readback.
     *
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     * @return bool true if capture succeeded or not a registry file, false if readback validation failed
     */
    private function captureAndValidateRegistry(?array &$registry, string $relativePath, string $rewritten): bool
    {
        if ($registry === null || $relativePath !== $registry['path']) {
            return true;
        }
        $registry['snapshot'] = $this->writtenRegistrySnapshot($relativePath, $rewritten);
        return $registry['snapshot'] !== null;
    }

    /**
     * Phase 2: Atomically move all temporary files to their destinations.
     *
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array<string, string> $proposed
     * @param array<string, string> $tempFiles
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}, applied?: bool}|null $registry
     * @return array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool}
     */
    private function moveStagingToDestinations(
        array $sources,
        array $proposed,
        array $tempFiles,
        ?array &$registry,
    ): array {
        $applied = [];
        $registryWasAbsent = $registry !== null && $registry['snapshot'] === null;
        foreach ($proposed as $relativePath => $rewritten) {
            $result = $this->processFileMove(
                $applied,
                $sources,
                $tempFiles,
                $registry,
                $registryWasAbsent,
                $relativePath,
                $rewritten,
            );
            if ($result !== null) {
                return $result;
            }
        }
        return $this->outcome($applied, null, false);
    }

    /**
     * @param array<string, true> $applied
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array<string, string> $tempFiles
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}, applied?: bool}|null $registry
     * @return array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool}|null
     */
    private function processFileMove(
        array &$applied,
        array $sources,
        array $tempFiles,
        ?array &$registry,
        bool $registryWasAbsent,
        string $relativePath,
        string $rewritten,
    ): ?array {
        if ($this->moveInterrupted()) {
            return $this->interruptedOutcome($applied);
        }
        $validateResult = $this->validateRegistryForSourceMove($applied, $registry, $relativePath);
        if ($validateResult !== null) {
            return $validateResult;
        }
        $target = rtrim($this->root, '/') . '/' . $relativePath;
        $tempPath = $tempFiles[$relativePath];
        $source = $sources[$relativePath] ?? null;
        return $this->moveAndRecordFile(
            $applied,
            $tempPath,
            $target,
            $source,
            $registry,
            $registryWasAbsent,
            $relativePath,
            $rewritten,
        );
    }

    /**
     * @param array<string, true> $applied
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}, applied?: bool}|null $registry
     * @return array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool}|null
     */
    private function validateRegistryForSourceMove(array &$applied, ?array &$registry, string $relativePath): ?array
    {
        if ($registry !== null && $relativePath === $registry['path']) {
            return null;
        }
        return $this->validateRegistryIfNeeded($applied, $registry);
    }

    private function moveInterrupted(): bool
    {
        try {
            return $this->interrupted();
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * @param array<string, true> $applied
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}, applied?: bool}|null $registry
     * @return array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool}|null
     */
    private function validateRegistryIfNeeded(
        array &$applied,
        ?array &$registry,
    ): ?array {
        if (!$this->shouldValidateRegistry($registry)) {
            return null;
        }
        /** @var array{path: string, snapshot: array{content: string, fingerprint: string, device: int, inode: int, mode: int}} $validatedRegistry */
        $validatedRegistry = $registry;
        assert($validatedRegistry !== null);
        return $this->validateRegistryBeforeMove($applied, $validatedRegistry);
    }

    /**
     * @param array<string, true> $applied
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}, applied?: bool}|null $registry
     * @param array{content: string, fingerprint: string, device: int, inode: int, mode: int}|null $source
     * @return array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool}|null
     */
    private function moveAndRecordFile(
        array &$applied,
        string $tempPath,
        string $target,
        ?array $source,
        ?array &$registry,
        bool $registryWasAbsent,
        string $relativePath,
        string $rewritten,
    ): ?array {
        $failure = $this->moveSingleStagedFile(
            $relativePath,
            $tempPath,
            $target,
            $source,
            $registry,
            $registryWasAbsent,
        );
        if ($failure instanceof DiagnosticCode) {
            return $this->outcome($applied, $failure, false);
        }
        $this->recordApplied($applied, $relativePath);

        // Capture and validate registry after successful move
        if ($registry !== null && $relativePath === $registry['path']) {
            if (!$this->captureAndValidateRegistry($registry, $relativePath, $rewritten)) {
                return $this->outcome($applied, DiagnosticCode::ApplyCheckFailed, false);
            }
        }
        return null;
    }

    /**
     * @param array<string, true> $applied
     * @return array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool}
     */
    private function interruptedOutcome(array $applied): array
    {
        return $this->outcome($applied, DiagnosticCode::Interrupted, true);
    }

    /**
     * @param array<string, true> $applied
     */
    private function recordApplied(array &$applied, string $relativePath): void
    {
        $applied[$relativePath] = true;
    }

    /**
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     */
    private function shouldValidateRegistry(?array $registry): bool
    {
        return $registry !== null && $registry['snapshot'] !== null;
    }

    /**
     * @param array<string, true> $applied
     * @param array{path: string, snapshot: array{content: string, fingerprint: string, device: int, inode: int, mode: int}} $registry
     * @return array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool}|null
     */
    private function validateRegistryBeforeMove(array &$applied, array &$registry): ?array
    {
        $registrySnapshot = $registry['snapshot'];
        assert($registrySnapshot !== null);
        try {
            $this->reader->assertUnchanged($registry['path'], $registrySnapshot, $this->limits->maxFileBytes);
        } catch (Throwable) {
            return $this->outcome($applied, DiagnosticCode::ApplyCheckFailed, false);
        }
        return null;
    }

    /**
     * Execute the stage-then-publish flow with proper cleanup on failure.
     * Staging is done inside the try block so staging exceptions reach failure mapping.
     *
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array<string, string> $proposed
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}, applied?: bool}|null $registry
     * @return array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool}
     */
    private function executeStageAndPublish(
        array $sources,
        array $proposed,
        ?array $registry,
    ): array {
        $tempFiles = [];
        try {
            $this->writeProposedToStaging($sources, $proposed, $tempFiles);
            return $this->moveStagingToDestinations($sources, $proposed, $tempFiles, $registry);
        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);
        } catch (Throwable) {
            return $this->outcome([], DiagnosticCode::ApplyTempFailed, false);
        } finally {
            $this->cleanupTempFiles($tempFiles);
        }
    }

    /**
     * Clean up temporary files created during staging.
     *
     * @param array<string, string> $tempFiles
     */
    private function cleanupTempFiles(array $tempFiles): void
    {
        foreach ($tempFiles as $tempPath) {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    /**
     * @return array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool}
     */
    private function handleRuntimeException(RuntimeException $e): array
    {
        $failure = match ($e->getMessage()) {
            'Interrupted' => DiagnosticCode::Interrupted,
            'Write failed' => DiagnosticCode::ApplyWriteFailed,
            'Chmod failed' => DiagnosticCode::ApplyModeFailed,
            default => DiagnosticCode::ApplyTempFailed,
        };
        return $this->outcome([], $failure, $e->getMessage() === 'Interrupted');
    }

    /**
     * Stage and publish: write temp files on destination filesystems, then move into place.
     *
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array<string, string> $proposed
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}, applied?: bool}|null $registry
     * @return array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool}
     */
    private function applyDestinationsTwoPhase(array $sources, array $proposed, ?array $registry): array
    {
        if ($proposed === []) {
            return $this->outcome([], null, false);
        }
        return $this->executeStageAndPublish($sources, $proposed, $registry);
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
