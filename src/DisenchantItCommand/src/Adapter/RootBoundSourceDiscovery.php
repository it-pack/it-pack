<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use ItPack\DisenchantItCommand\Contract\PathException as RuntimeException;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryInterface;

final readonly class RootBoundSourceDiscovery implements ResolvedSourceDiscoveryInterface
{
    public function __construct(private string $root, private ResolvedSourceDiscoveryInterface $discovery)
    {
    }

    public function discover(
        array $configuration,
        string $root,
        string $invocationDirectory,
        string $configurationDirectory,
    ): array {
        if ($root !== $this->root) {
            throw new RuntimeException('Discovery root does not match the pinned root.');
        }

        return $this->discovery->discover($configuration, $this->root, $invocationDirectory, $configurationDirectory);
    }
}
