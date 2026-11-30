<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

use InvalidArgumentException;
use RuntimeException;
use ValueError;

interface ConfigurationResolverInterface
{
    /**
     * @param array<string, string> $environment Explicitly allowlisted environment values.
     * @param ?list<string> $paths
     * @param ?list<string> $excludes
     * @return array{values: array<string, mixed>, origins: array<string, string>}
     * @throws InvalidArgumentException|ValueError If configuration is invalid.
     * @throws RuntimeException If configuration cannot be read.
     */
    public function resolve(
        string $directory,
        ?string $file,
        array $environment = [],
        ?array $paths = null,
        ?array $excludes = null,
    ): array;
}
