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
     * apply each file with a guarded, same-filesystem atomic replacement. A failed
     * or interrupted apply stops at the first affected file and reports known
     * partial application; it never rolls back already-written files.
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
        $promotion = $values['promotion'] ?? [];
        $planned = $this->planSources($sources, $scope, $minimum, $registry, is_array($promotion) ? $promotion : []);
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
        $outcome = $this->applyProposed($sources, $planned['proposed'], $registry);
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
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array<string, string> $proposed
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     * @return array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool}
     */
    private function applyProposed(
        array $sources,
        array $proposed,
        ?array $registry,
    ): array {
        $failure = $this->destinationsUnchanged($sources, $proposed);
        if ($failure !== null) {
            return $this->outcome([], $failure, $failure === DiagnosticCode::Interrupted);
        }
        return $this->applyDestinations($sources, $proposed, $registry);
    }

    /**
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array<string, string> $proposed
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     * @return array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool}
     */
    private function applyDestinations(array $sources, array $proposed, ?array $registry): array
    {
        $applied = [];
        foreach ($proposed as $relativePath => $rewritten) {
            if ($this->interrupted()) {
                return $this->outcome($applied, DiagnosticCode::Interrupted, true);
            }
            $failure = $this->applyGuardedDestination($relativePath, $rewritten, $sources, $registry);
            if ($failure instanceof DiagnosticCode) {
                return $this->outcome($applied, $failure, false);
            }
            $applied[$relativePath] = true;
            if (!$this->captureWrittenRegistry($registry, $relativePath, $rewritten)) {
                return $this->outcome($applied, DiagnosticCode::ApplyCheckFailed, false);
            }
        }

        return $this->outcome($applied, null, false);
    }

    /**
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     */
    private function applyGuardedDestination(
        string $path,
        string $bytes,
        array $sources,
        ?array $registry,
    ): ?DiagnosticCode {
        if ($path !== ($registry['path'] ?? null) && !$this->registryIsValid($registry)) {
            return DiagnosticCode::ApplyCheckFailed;
        }
        return $this->applyDestination($path, $bytes, $sources);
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

    /** @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources */
    private function applyDestination(string $path, string $bytes, array $sources): ?DiagnosticCode
    {
        return isset($sources[$path])
            ? $this->applyOne($path, $bytes, $sources[$path])
            : $this->createRegistry($path, $bytes, $sources);
    }

    /**
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     */
    private function registryIsValid(?array $registry): bool
    {
        if ($registry === null) {
            return true;
        }
        if ($registry['snapshot'] === null) {
            return false;
        }
        try {
            $this->reader->assertUnchanged(
                $registry['path'],
                $registry['snapshot'],
                $this->limits->maxFileBytes,
            );
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources */
    private function createRegistry(string $relativePath, string $bytes, array $sources): ?DiagnosticCode
    {
        if (!$this->sourceRootUnchanged($sources) || !$this->safeMissingRegistry($relativePath)) {
            return DiagnosticCode::ApplyCheckFailed;
        }
        $target = rtrim($this->root, '/') . '/' . $relativePath;
        $temporary = @tempnam(dirname($target), '.disenchant-');
        if ($temporary === false) {
            return DiagnosticCode::ApplyTempFailed;
        }
        try {
            return $this->writeRegistryTemp($relativePath, $temporary, $target, $bytes);
        } finally {
            $this->removeTemporaryFile($temporary);
        }
    }

    /** @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources */
    private function sourceRootUnchanged(array $sources): bool
    {
        foreach ($sources as $path => $snapshot) {
            try {
                $this->reader->assertUnchanged($path, $snapshot, $this->limits->maxFileBytes);
                return true;
            } catch (Throwable) {
                return false;
            }
        }
        return false;
    }

    private function writeRegistryTemp(string $path, string $temporary, string $target, string $bytes): ?DiagnosticCode
    {
        if (realpath(dirname($temporary)) !== realpath(dirname($target))) {
            return DiagnosticCode::ApplyTempFailed;
        }
        if (@file_put_contents($temporary, $bytes) !== strlen($bytes)) {
            return DiagnosticCode::ApplyWriteFailed;
        }
        if (!@chmod($temporary, 0o666 & ~umask())) {
            return DiagnosticCode::ApplyModeFailed;
        }
        return $this->publishRegistry($path, $temporary, $target);
    }

    private function publishRegistry(string $relativePath, string $temporary, string $target): ?DiagnosticCode
    {
        if (!$this->safeMissingRegistry($relativePath)) {
            return DiagnosticCode::ApplyCheckFailed;
        }
        return @link($temporary, $target) ? null : DiagnosticCode::ApplyRenameFailed;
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
     * @param array{content: string, fingerprint: string, device: int, inode: int, mode: int} $source
     */
    private function applyOne(string $relativePath, string $rewritten, array $source): ?DiagnosticCode
    {
        try {
            $this->reader->assertUnchanged($relativePath, $source, $this->limits->maxFileBytes);
        } catch (Throwable) {
            return DiagnosticCode::ApplyCheckFailed;
        }

        return $this->apply($relativePath, $this->root . '/' . $relativePath, $rewritten, $source);
    }

    /**
     * Atomically replace $target with $bytes by writing a sibling temp file in the
     * destination directory (so the rename stays on one filesystem) and renaming it
     * over the target. The temp file inherits the original permission bits. The
     * staging file must resolve to the target's own directory; a temp file created
     * elsewhere (for example a system-temp fallback) is rejected so there is no
     * cross-filesystem copy and a staging failure is reported.
     *
     * @param array{content: string, fingerprint: string, device: int, inode: int, mode: int} $source
     */
    private function apply(string $relativePath, string $target, string $bytes, array $source): ?DiagnosticCode
    {
        $temporary = false;
        try {
            $temporary = @tempnam(dirname($target), '.disenchant-');
            if ($temporary === false) {
                return DiagnosticCode::ApplyTempFailed;
            }
            $expected = realpath(dirname($target));
            $actual = realpath(dirname($temporary));
            if ($expected === false || $actual !== $expected) {
                return DiagnosticCode::ApplyTempFailed;
            }

            return $this->writeAndRenameTempFile($temporary, $bytes, $target, $source, $relativePath);
        } catch (Throwable) {
            return DiagnosticCode::ApplyTempFailed;
        } finally {
            $this->removeTemporaryFile($temporary);
        }
    }

    /**
     * @param array{content: string, fingerprint: string, device: int, inode: int, mode: int} $source
     */
    private function writeAndRenameTempFile(
        string $temporary,
        string $bytes,
        string $target,
        array $source,
        string $relativePath,
    ): ?DiagnosticCode {
        if (@file_put_contents($temporary, $bytes) !== strlen($bytes)) {
            return DiagnosticCode::ApplyWriteFailed;
        }
        if (!@chmod($temporary, $source['mode'] & 0o7777)) {
            return DiagnosticCode::ApplyModeFailed;
        }
        // Revalidate the source identity, type and content fingerprint immediately
        // before the rename. This reduces accidental overwrites but does not make the
        // replacement race-proof against concurrent path or symlink replacement.
        try {
            $this->reader->assertUnchanged($relativePath, $source, $this->limits->maxFileBytes);
        } catch (Throwable) {
            return DiagnosticCode::ApplyCheckFailed;
        }

        return @rename($temporary, $target) ? null : DiagnosticCode::ApplyRenameFailed;
    }

    private function removeTemporaryFile(string|false $temporary): void
    {
        if ($temporary !== false) {
            try {
                @unlink($temporary);
            } catch (Throwable) {
                // Cleanup must not replace the apply failure, and no independent
                // reporting path remains at this last-resort sink.
                // @runit-allow-empty-catch
            }
        }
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
