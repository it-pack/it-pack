<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Factory;

use Closure;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryInterface;
use RuntimeException;

final readonly class ResolvedSourceDiscoveryFactory implements ResolvedSourceDiscoveryFactoryInterface
{
    /** @param Closure(string, int, int, int, int): ResolvedSourceDiscoveryInterface $builder */
    public function __construct(private Closure $builder)
    {
    }

    /**
     * Requires a stable, canonical root: path checks cannot prevent concurrent
     * filesystem replacement or authorize later reads of discovered files.
     */
    public function build(
        string $root,
        int $maxFiles = 10000,
        int $maxFileBytes = 1000000,
        int $maxTotalBytes = 104857600,
        int $maxEntries = 100000,
    ): ResolvedSourceDiscoveryInterface {
        if (
            $root === '' || $root[0] !== '/' || strlen($root) > 4096
            || str_contains($root, '\\') || str_contains($root, ':')
            || preg_match('//u', $root) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $root) === 1
        ) {
            throw new RuntimeException('Invalid discovery root.');
        }
        $current = '';
        foreach (explode('/', ltrim($root, '/')) as $component) {
            if ($root === '/' && $component === '') {
                continue;
            }
            if ($component === '' || $component === '.' || $component === '..') {
                throw new RuntimeException('Invalid discovery root.');
            }
            $current .= '/' . $component;
            clearstatcache(true, $current);
            if (is_link($current)) {
                throw new RuntimeException('Symlink in discovery root.');
            }
        }
        $canonical = realpath($root);
        if ($canonical === false || $canonical !== $root || !is_dir($root) || !is_readable($root)) {
            throw new RuntimeException('Discovery root must be a canonical readable directory.');
        }

        return ($this->builder)($canonical, $maxFiles, $maxFileBytes, $maxTotalBytes, $maxEntries);
    }
}
