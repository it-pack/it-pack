<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Factory;

use Closure;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Contract\SourceLimits;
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
        int $maxFiles = SourceLimits::DEFAULT_MAX_FILES,
        int $maxFileBytes = SourceLimits::DEFAULT_MAX_FILE_BYTES,
        int $maxTotalBytes = SourceLimits::DEFAULT_MAX_TOTAL_BYTES,
        int $maxEntries = SourceLimits::DEFAULT_MAX_ENTRIES,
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
