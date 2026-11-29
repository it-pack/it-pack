<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

interface ConfigurationResolverInterface
{
    /**
     * @param array<string, string> $environment Explicitly allowlisted environment values.
     * @param ?list<string> $paths
     * @param ?list<string> $excludes
     * @return array{values: array<string, mixed>, origins: array<string, string>}
     */
    public function resolve(
        string $directory,
        ?string $file,
        array $environment = [],
        ?array $paths = null,
        ?array $excludes = null,
    ): array;
}
