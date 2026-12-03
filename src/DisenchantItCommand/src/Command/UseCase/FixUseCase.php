<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use InvalidArgumentException;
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

final readonly class FixUseCase implements UseCaseInterface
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
        [$configuration, $fqcn, $minimum, $verifySyntax] = $resolved;
        $sources = $this->readSources($request, $configuration);
        if ($sources instanceof ResultInterface) {
            return $sources;
        }

        return $this->planAndApply($sources, $fqcn, $minimum, $verifySyntax, $request->dryRun === true);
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
     */
    private function planAndApply(
        array $sources,
        bool $fqcn,
        int $minimum,
        bool $verifySyntax,
        bool $dryRun,
    ): ResultInterface {
        $planned = $this->planSources($sources, $fqcn, $minimum);
        if ($planned instanceof ResultInterface) {
            return $planned;
        }
        if ($this->exceedsChangeLimit($planned)) {
            return $this->failure(Status::Failed, DiagnosticCode::PlanLimit);
        }
        $verification = $this->verifyProposed($planned['proposed'], $verifySyntax);
        if ($verification instanceof ResultInterface) {
            return $verification;
        }
        if ($verification === VerificationStatus::Failed) {
            return $this->verifyFailure($planned, $verification);
        }
        if ($dryRun) {
            return $this->buildResult(Status::Success, $planned, $verification, 0, ApplicationStatus::NotAttempted);
        }

        return $this->applyPlan($sources, $planned, $verification);
    }

    /**
     * @param array{changes: list<Change>, files: int, proposed: array<string, string>} $planned
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     */
    private function applyPlan(array $sources, array $planned, VerificationStatus $verification): ResultInterface
    {
        $outcome = $this->applyProposed($sources, $planned['proposed']);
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
     * @return array{applied: list<string>, failure: ?DiagnosticCode, interrupted: bool}
     */
    private function applyProposed(array $sources, array $proposed): array
    {
        $applied = [];
        foreach ($proposed as $relativePath => $rewritten) {
            if ($this->interrupted()) {
                return $this->outcome($applied, DiagnosticCode::Interrupted, true);
            }
            $failure = $this->applyOne($relativePath, $rewritten, $sources[$relativePath]);
            if ($failure instanceof DiagnosticCode) {
                return $this->outcome($applied, $failure, false);
            }
            $applied[$relativePath] = true;
        }

        return $this->outcome($applied, null, false);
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

        return $this->apply($this->root . '/' . $relativePath, $rewritten, $source['mode']);
    }

    /**
     * Atomically replace $target with $bytes by writing a sibling temp file in the
     * destination directory (so the rename stays on one filesystem) and renaming it
     * over the target. The temp file inherits the original permission bits. There is
     * no fallback to another filesystem; a staging failure is reported.
     */
    private function apply(string $target, string $bytes, int $mode): ?DiagnosticCode
    {
        $temporary = false;
        try {
            $temporary = @tempnam(dirname($target), '.disenchant-');
            if ($temporary === false) {
                return DiagnosticCode::ApplyTempFailed;
            }

            return $this->writeAndRenameTempFile($temporary, $bytes, $target, $mode);
        } catch (Throwable) {
            return DiagnosticCode::ApplyTempFailed;
        } finally {
            $this->removeTemporaryFile($temporary);
        }
    }

    private function writeAndRenameTempFile(
        string $temporary,
        string $bytes,
        string $target,
        int $mode,
    ): ?DiagnosticCode {
        if (@file_put_contents($temporary, $bytes) !== strlen($bytes)) {
            return DiagnosticCode::ApplyWriteFailed;
        }
        if (!@chmod($temporary, $mode & 0o7777)) {
            return DiagnosticCode::ApplyModeFailed;
        }

        return @rename($temporary, $target) ? null : DiagnosticCode::ApplyRenameFailed;
    }

    private function removeTemporaryFile(string|false $temporary): void
    {
        if ($temporary !== false) {
            try {
                @unlink($temporary);
            } catch (Throwable) {
                // Cleanup must not replace the apply failure.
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
