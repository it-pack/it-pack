<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

use InvalidArgumentException;

final readonly class SourceLimits
{
    public const int DEFAULT_MAX_FILES = ResolvedSourceDiscoveryFactoryInterface::DEFAULT_MAX_FILES;

    public const int DEFAULT_MAX_FILE_BYTES = ResolvedSourceDiscoveryFactoryInterface::DEFAULT_MAX_FILE_BYTES;

    public const int DEFAULT_MAX_TOTAL_BYTES = ResolvedSourceDiscoveryFactoryInterface::DEFAULT_MAX_TOTAL_BYTES;

    public const int DEFAULT_MAX_ENTRIES = ResolvedSourceDiscoveryFactoryInterface::DEFAULT_MAX_ENTRIES;

    public function __construct(
        public int $maxFiles = self::DEFAULT_MAX_FILES,
        public int $maxFileBytes = self::DEFAULT_MAX_FILE_BYTES,
        public int $maxTotalBytes = self::DEFAULT_MAX_TOTAL_BYTES,
        public int $maxEntries = self::DEFAULT_MAX_ENTRIES,
    ) {
        if (min($maxFiles, $maxFileBytes, $maxTotalBytes, $maxEntries) < 1 || $maxFileBytes > 1000000) {
            throw new InvalidArgumentException('Invalid discovery limits.');
        }
    }
}
