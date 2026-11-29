<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

interface ResolvedSourceDiscoveryFactoryInterface
{
    public function build(
        string $root,
        int $maxFiles = 10000,
        int $maxFileBytes = 1000000,
        int $maxTotalBytes = 104857600,
        int $maxEntries = 100000,
    ): ResolvedSourceDiscoveryInterface;
}
