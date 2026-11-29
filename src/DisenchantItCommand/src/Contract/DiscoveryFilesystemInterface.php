<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

interface DiscoveryFilesystemInterface
{
    /**
     * Inspect a root-relative path without following symlinks. Implementations must
     * check every component beneath the same root. These checks do not provide
     * race-proof containment against concurrent filesystem changes.
     * Missing, inaccessible or unreadable files and directories must fail explicitly.
     * These operations do not establish a snapshot across calls or later reads.
     *
     * @return array{type: 'file'|'directory'|'symlink'|'other', size: int}
     */
    public function inspect(string $path): array;

    /**
     * Validate a registry destination beneath the pinned root without following
     * symlinks, including every parent component. Return the existing regular file's
     * size, or null when only its final component does not exist. Reject inaccessible,
     * substituted or non-regular destinations; never create or read the destination.
     */
    public function registrySize(string $path): ?int;

    /**
     * List names in a directory with the same no-follow and containment checks.
     * Implementations must reject unreadable or substituted paths and enforce the
     * supplied maximum before retaining more entries.
     *
     * @return list<string>
     */
    public function children(string $path, int $maximum): array;
}
