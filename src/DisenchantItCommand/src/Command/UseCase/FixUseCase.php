<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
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
        [$configuration, $fqcn, $minimum] = $resolved;
        $sources = $this->readSources($request, $configuration);
        if ($sources instanceof ResultInterface) {
            return $sources;
        }

        $dryRun = $request->dryRun === true;

        return $this->planAndApply($sources, $fqcn, $minimum, $dryRun);
    }

    private function validateRequest(RequestInterface $request): void
    {
        if ($request->command !== self::COMMAND) {
            throw new ValueError('Unsupported fix command.');
        }
    }

    /**
     * Compute every proposed output first, then apply only after the whole plan
     * validates; when an apply fails mid-pass, roll back writes already
     * committed on a best-effort basis.
     *
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     */
    private function planAndApply(array $sources, bool $fqcn, int $minimum, bool $dryRun): ResultInterface
    {
        $planned = $this->planSources($sources, $fqcn, $minimum);
        if ($planned instanceof ResultInterface) {
            return $planned;
        }
        $changes = $planned['changes'];
        $files = $planned['files'];
        /** @var array<string, string> $proposed */
        $proposed = $planned['proposed'];

        $applied = [];
        if (!$dryRun) {
            $applied = $this->applyProposed($sources, $proposed);
            if ($applied instanceof ResultInterface) {
                return $applied;
            }
        }

        try {
            return $this->resultFactory->build(
                self::COMMAND,
                Status::Success,
                true,
                counts: ['files' => $files, 'changes' => count($changes), 'applied' => count($applied)],
                changes: $changes,
            );
        } catch (InvalidArgumentException) {
            return $this->failure(Status::Failed, DiagnosticCode::PlanLimit);
        }
    }

    /**
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $applied
     */
    private function applyFailure(array $applied, DiagnosticCode $reason): ResultInterface
    {
        $rollbackFailed = false;
        foreach ($applied as $relativePath => $source) {
            $target = $this->root . '/' . $relativePath;
            if ($this->apply($target, $source['content'], $source['mode']) instanceof DiagnosticCode) {
                $rollbackFailed = true;
            }
        }

        $diagnostics = [DiagnosticCode::ApplyFailed, $reason];
        if ($rollbackFailed) {
            $diagnostics[] = DiagnosticCode::RollbackFailed;
        }
        return $this->resultFactory->withDiagnosticCodes(
            self::COMMAND,
            Status::Failed,
            false,
            diagnostics: $diagnostics,
        );
    }

    /**
     * @param array<string, string> $proposed
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @return array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}>|ResultInterface
     */
    private function applyProposed(
        array $sources,
        array $proposed,
    ): array|ResultInterface {
        $applied = [];
        foreach ($proposed as $relativePath => $rewritten) {
            $source = $sources[$relativePath];
            try {
                $this->reader->assertUnchanged($relativePath, $source, $this->limits->maxFileBytes);
            } catch (Throwable) {
                return $this->applyFailure($applied, DiagnosticCode::ApplyCheckFailed);
            }
            $target = $this->root . '/' . $relativePath;
            $failure = $this->apply($target, $rewritten, $source['mode']);
            if ($failure instanceof DiagnosticCode) {
                return $this->applyFailure($applied, $failure);
            }
            $applied[$relativePath] = $source;
        }

        return $applied;
    }

    /**
     * Atomically replace $target with $bytes by writing a sibling temp file and
     * renaming it over the target, so a crash or short write never truncates the
     * original source. The temp file inherits the original permission bits so the
     * rename does not silently change the target's mode.
     */
    private function apply(string $target, string $bytes, int $mode): ?DiagnosticCode
    {
        $temporary = false;
        try {
            $temporary = @tempnam(sys_get_temp_dir(), 'disenchant-');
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
                // Cleanup must not interrupt rollback or replace the apply failure.
            }
        }
    }
}
