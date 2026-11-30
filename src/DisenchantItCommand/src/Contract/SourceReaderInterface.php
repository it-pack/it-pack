<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

interface SourceReaderInterface
{
    /**
     * Read root-relative paths as bytes, failing rather than returning a partial set.
     *
     * @param list<string> $paths
     * @return array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}>
     * Expected failures distinguish unsafe or changed paths from input limits
     * using the corresponding exceptions in this namespace.
     */
    public function read(array $paths, int $maxFileBytes, int $maxTotalBytes): array;

    /**
     * Detect ordinary changes since reading, including replacement and content edits.
     * This is not an adversarial race-proof check and must be repeated before writing.
     *
     * @param array{content: string, fingerprint: string, device: int, inode: int, mode: int} $snapshot
     */
    public function assertUnchanged(string $path, array $snapshot, int $maxFileBytes): void;
}
