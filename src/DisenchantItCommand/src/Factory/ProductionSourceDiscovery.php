<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Factory;

use ItPack\DisenchantItCommand\Adapter\FinderDiscoveryFilesystem;
use ItPack\DisenchantItCommand\Adapter\RootBoundSourceDiscovery;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Core\ResolvedSourceDiscovery;
use ItPack\DisenchantItCommand\Core\SourceDiscovery;
use Symfony\Component\Finder\Finder;

final class ProductionSourceDiscovery
{
    public static function factory(): ResolvedSourceDiscoveryFactory
    {
        return new ResolvedSourceDiscoveryFactory(
            static fn (
                string $root,
                int $files,
                int $bytes,
                int $total,
                int $entries,
            ): ResolvedSourceDiscoveryInterface =>
                new RootBoundSourceDiscovery(
                    $root,
                    new ResolvedSourceDiscovery(
                        new SourceDiscovery(
                            new FinderDiscoveryFilesystem($root, static fn (): Finder => new Finder()),
                            $files,
                            $bytes,
                            $total,
                            $entries,
                        ),
                    ),
                ),
        );
    }
}
