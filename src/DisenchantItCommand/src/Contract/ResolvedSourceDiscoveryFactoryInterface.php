<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

interface ResolvedSourceDiscoveryFactoryInterface
{
    public const int DEFAULT_MAX_FILES = 10000;

    public const int DEFAULT_MAX_FILE_BYTES = 1000000;

    public const int DEFAULT_MAX_TOTAL_BYTES = 104857600;

    public const int DEFAULT_MAX_ENTRIES = 100000;

    public function build(
        string $root,
        int $maxFiles = self::DEFAULT_MAX_FILES,
        int $maxFileBytes = self::DEFAULT_MAX_FILE_BYTES,
        int $maxTotalBytes = self::DEFAULT_MAX_TOTAL_BYTES,
        int $maxEntries = self::DEFAULT_MAX_ENTRIES,
    ): ResolvedSourceDiscoveryInterface;
}
