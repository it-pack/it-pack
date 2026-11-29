<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

interface ResolvedSourceDiscoveryInterface
{
    /**
     * The discovery dependency must be pinned to $root. Configuration and invocation
     * directories specify the bases of file and CLI exclusions respectively.
     * Results are sorted paths relative to $root; no source content is read.
     *
     * @param array{values: array<string, mixed>, origins: array<string, string>} $configuration
     * @return list<string>
     */
    public function discover(
        array $configuration,
        string $root,
        string $invocationDirectory,
        string $configurationDirectory,
    ): array;
}
