<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Core;

use ItPack\DisenchantItCommand\Contract\DiscoveryFilesystemInterface;
use ItPack\DisenchantItCommand\Contract\SourceDiscoveryInterface;
use RuntimeException;

final readonly class SourceDiscovery implements SourceDiscoveryInterface
{
    public function __construct(
        private DiscoveryFilesystemInterface $filesystem,
        private int $maxFiles = 10000,
        private int $maxFileBytes = 1000000,
        private int $maxTotalBytes = 104857600,
        private int $maxEntries = 100000,
    ) {
        if (min($maxFiles, $maxFileBytes, $maxTotalBytes, $maxEntries) < 1 || $maxFileBytes > 1000000) {
            throw new RuntimeException('Invalid discovery limits.');
        }
    }

    public function discover(array $paths, array $exclusions = [], ?string $registry = null): array
    {
        if ($paths === [] || count($paths) > $this->maxEntries || count($exclusions) > $this->maxEntries) {
            throw new RuntimeException('Invalid discovery selection.');
        }
        foreach ([...$paths, ...$exclusions, ...($registry === null ? [] : [$registry])] as $path) {
            $this->validatePath($path);
        }
        foreach ($exclusions as $exclusion) {
            if (strpbrk($exclusion, '*?[') !== false) {
                throw new RuntimeException('Glob exclusions are not supported.');
            }
        }
        if ($registry === '') {
            throw new RuntimeException('Invalid registry destination.');
        }
        $excludedPaths = array_fill_keys([...$exclusions, 'tests', 'fixtures'], true);
        $files = [];
        $seen = [];
        $total = 0;
        if ($registry !== null) {
            $registrySize = $this->filesystem->registrySize($registry);
            if ($registrySize !== null && ($registrySize < 0 || $registrySize > $this->maxTotalBytes)) {
                throw new RuntimeException('Source input limit exceeded.');
            }
            $total = $registrySize ?? 0;
        }
        $entries = 0;
        $stack = [];
        sort($paths, SORT_STRING);
        foreach ($paths as $path) {
            $stack[] = [$path, true];
        }
        while ($stack !== []) {
            [$path, $explicit] = array_pop($stack);
            if (++$entries > $this->maxEntries) {
                throw new RuntimeException('Discovery entry limit exceeded.');
            }
            $excluded = $path === $registry || isset($excludedPaths['']);
            $prefix = '';
            foreach (explode('/', $path) as $component) {
                $prefix = $prefix === '' ? $component : $prefix . '/' . $component;
                if (isset($excludedPaths[$prefix]) || in_array($component, ['vendor', 'var', 'generated'], true)) {
                    $excluded = true;
                    break;
                }
            }
            if ($excluded) {
                if ($explicit) {
                    throw new RuntimeException('Explicit path is excluded.');
                }
                continue;
            }
            if (isset($seen[$path]) && !$explicit) {
                continue;
            }
            $entry = $this->filesystem->inspect($path);
            if ($entry['type'] === 'directory') {
                if (isset($seen[$path])) {
                    continue;
                }
                $seen[$path] = true;
                $remaining = $this->maxEntries - $entries - count($stack);
                if ($remaining < 0) {
                    throw new RuntimeException('Discovery entry limit exceeded.');
                }
                $children = $this->filesystem->children($path, $remaining);
                if (count($children) > $remaining) {
                    throw new RuntimeException('Discovery entry limit exceeded.');
                }
                sort($children, SORT_STRING);
                foreach ($children as $child) {
                    if ($child === '' || str_contains($child, '/')) {
                        throw new RuntimeException('Invalid directory entry.');
                    }
                    $next = $path === '' ? $child : $path . '/' . $child;
                    $this->validatePath($next);
                    $stack[] = [$next, false];
                }
                continue;
            }
            if ($entry['type'] !== 'file') {
                throw new RuntimeException('Unsafe source entry.');
            }
            if (!str_ends_with($path, '.php')) {
                if ($explicit) {
                    throw new RuntimeException('Unsupported source extension.');
                }
                continue;
            }
            if (isset($seen[$path])) {
                continue;
            }
            $seen[$path] = true;
            if (
                $entry['size'] < 0
                || $entry['size'] > $this->maxFileBytes
                || $entry['size'] > $this->maxTotalBytes - $total
                || count($files) >= $this->maxFiles
            ) {
                throw new RuntimeException('Source input limit exceeded.');
            }
            $total += $entry['size'];
            $files[] = $path;
        }
        if ($files === []) {
            throw new RuntimeException('No source files matched.');
        }
        sort($files, SORT_STRING);

        return $files;
    }

    private function validatePath(string $path): void
    {
        if (
            strlen($path) > 4096
            || str_contains($path, '\\')
            || str_contains($path, ':')
            || preg_match('//u', $path) !== 1
            || preg_match('/[\x00-\x1f\x7f]/', $path) === 1
            || ($path !== '' && preg_match('~(?:^|/)(?:\.{1,2}|)(?:/|$)~', $path) === 1)
        ) {
            throw new RuntimeException('Invalid discovery path.');
        }
    }
}
