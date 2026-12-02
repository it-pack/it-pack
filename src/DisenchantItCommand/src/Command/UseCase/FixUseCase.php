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
     * committed so the source tree is not left partially rewritten.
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
    private function applyFailure(array $applied): ResultInterface
    {
        foreach ($applied as $relativePath => $source) {
            $target = $this->root . '/' . $relativePath;
            if (!$this->apply($target, $source['content'], $source['mode'])) {
                return $this->failure(Status::Failed, DiagnosticCode::ApplyFailed);
            }
        }

        return $this->failure(Status::Failed, DiagnosticCode::ApplyFailed);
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
                return $this->applyFailure($applied);
            }
            $target = $this->root . '/' . $relativePath;
            if (!$this->apply($target, $rewritten, $source['mode'])) {
                return $this->applyFailure($applied);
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
    private function apply(string $target, string $bytes, int $mode): bool
    {
        $temporary = tempnam(sys_get_temp_dir(), 'disenchant-');
        if ($temporary === false) {
            return false;
        }
        try {
            if (file_put_contents($temporary, $bytes) !== strlen($bytes)) {
                return false;
            }
            if (!chmod($temporary, $mode & 0o7777)) {
                return false;
            }
            return rename($temporary, $target);
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
