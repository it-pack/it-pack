<?php

declare(strict_types=1);

namespace Tests\Support;

use ItPack\ConfigureIt\Core\ConfigurationDocumentFactory;
use ItPack\ConfigureIt\Core\ConfigurationPipeline;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use ItPack\DisenchantItCommand\Adapter\FinderDiscoveryFilesystem;
use ItPack\DisenchantItCommand\Core\ResolvedSourceDiscovery;
use ItPack\DisenchantItCommand\Core\SourceDiscovery;
use JsonSchema\Validator;
use Symfony\Component\Finder\Finder;

final class TestWiring
{
    public static function resolver(): ConfigurationResolver
    {
        return new ConfigurationResolver(
            new ConfigurationJsonDecoder(new Validator()),
            new ConfigurationDocumentFactory(),
            new ConfigurationPipeline(),
        );
    }

    public static function discovery(string $root): ResolvedSourceDiscovery
    {
        return new ResolvedSourceDiscovery(new SourceDiscovery(new FinderDiscoveryFilesystem(
            $root,
            static fn (): Finder => new Finder(),
        )));
    }
}
