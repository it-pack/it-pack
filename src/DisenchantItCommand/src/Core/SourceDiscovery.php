<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Core;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Contract\DiscoveryEmptyException;
use ItPack\DisenchantItCommand\Contract\DiscoveryFilesystemInterface;
use ItPack\DisenchantItCommand\Contract\InputLimitException;
use ItPack\DisenchantItCommand\Contract\PathException as RuntimeException;
use ItPack\DisenchantItCommand\Contract\SourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Contract\SourceLimits;
use ItPack\DisenchantItCommand\ValueObject\RelativePathPolicy;

final readonly class SourceDiscovery implements SourceDiscoveryInterface
{
    public function __construct(
        private DiscoveryFilesystemInterface $filesystem,
        private int $maxFiles = SourceLimits::DEFAULT_MAX_FILES,
        private int $maxFileBytes = SourceLimits::DEFAULT_MAX_FILE_BYTES,
        private int $maxTotalBytes = SourceLimits::DEFAULT_MAX_TOTAL_BYTES,
        private int $maxEntries = SourceLimits::DEFAULT_MAX_ENTRIES,
    ) {
        if (min($maxFiles, $maxFileBytes, $maxTotalBytes, $maxEntries) < 1 || $maxFileBytes > 1000000) {
            throw new InvalidArgumentException('Invalid discovery limits.');
        }
    }

    public function discover(array $paths, array $exclusions = [], ?string $registry = null): array
    {
        $this->validateSelection($paths, $exclusions, $registry);
        $excludedPaths = array_fill_keys($exclusions, true);
        $patterns = $this->exclusionPatterns($exclusions);
        $files = [];
        $seen = [];
        $total = $this->registryBytes($registry);
        $entries = 0;
        $stack = [];
        sort($paths, SORT_STRING);
        foreach ($paths as $path) {
            $stack[] = [$path, true];
        }
        while ($stack !== []) {
            [$path, $explicit] = array_pop($stack);
            if (++$entries > $this->maxEntries) {
                throw new InputLimitException('Discovery entry limit exceeded.');
            }
            $this->processEntry(
                $path,
                $explicit,
                $registry,
                $excludedPaths,
                $patterns,
                $seen,
                $stack,
                $entries,
                $files,
                $total,
            );
        }
        if ($files === []) {
            throw new DiscoveryEmptyException('No source files matched.');
        }
        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * @param list<string> $exclusions
     * @return list<string>
     */
    private function exclusionPatterns(array $exclusions): array
    {
        $patterns = [];
        foreach ($exclusions as $exclusion) {
            if (strpbrk($exclusion, '*?') !== false) {
                $patterns[] = $this->globRegex($exclusion);
            }
        }

        return $patterns;
    }

    /**
     * @param list<string> $paths
     * @param list<string> $exclusions
     */
    private function validateSelection(array $paths, array $exclusions, ?string $registry): void
    {
        $this->validateSelectionSize($paths, $exclusions);
        foreach ([...$paths, ...$exclusions] as $path) {
            $this->validatePath($path);
        }
        if ($registry !== null) {
            $this->validatePath($registry);
        }
        $this->validateExclusions($exclusions);
        if ($registry === '') {
            throw new RuntimeException('Invalid registry destination.');
        }
    }

    /**
     * @param list<string> $paths
     * @param list<string> $exclusions
     */
    private function validateSelectionSize(array $paths, array $exclusions): void
    {
        if (count($paths) > $this->maxEntries || count($exclusions) > $this->maxEntries) {
            throw new InputLimitException('Discovery selection limit exceeded.');
        }
        if ($paths === []) {
            throw new RuntimeException('Invalid discovery selection.');
        }
    }

    /** @param list<string> $exclusions */
    private function validateExclusions(array $exclusions): void
    {
        foreach ($exclusions as $exclusion) {
            if (strpbrk($exclusion, '[]') !== false) {
                throw new RuntimeException('Unsupported exclusion pattern.');
            }
        }
    }

    private function registryBytes(?string $registry): int
    {
        if ($registry === null) {
            return 0;
        }
        $size = $this->filesystem->registrySize($registry);
        $this->assertRegistrySize($size);

        return $size ?? 0;
    }

    private function assertRegistrySize(?int $size): void
    {
        if ($size !== null && ($size < 0 || $size > $this->maxTotalBytes)) {
            throw new InputLimitException('Source input limit exceeded.');
        }
    }

    /**
     * @param array<string, bool> $excludedPaths
     * @param list<string> $patterns
     * @param array<string, bool> $seen
     * @param list<array{string, bool}> $stack
     * @param list<string> $files
     */
    private function processEntry(
        string $path,
        bool $explicit,
        ?string $registry,
        array $excludedPaths,
        array $patterns,
        array &$seen,
        array &$stack,
        int $entries,
        array &$files,
        int &$total,
    ): void {
        if ($this->isExcluded($path, $registry, $excludedPaths, $patterns)) {
            $this->rejectExplicitExclusion($explicit);
            return;
        }
        if (isset($seen[$path]) && !$explicit) {
            return;
        }
        $entry = $this->filesystem->inspect($path);
        if ($entry['type'] === 'directory') {
            $this->processDirectory($path, $seen, $stack, $entries);
            return;
        }
        $this->processFile($path, $explicit, $entry, $seen, $files, $total);
    }

    private function rejectExplicitExclusion(bool $explicit): void
    {
        if ($explicit) {
            throw new RuntimeException('Explicit path is excluded.');
        }
    }

    /**
     * @param array<string, bool> $excludedPaths
     * @param list<string> $patterns
     */
    private function isExcluded(string $path, ?string $registry, array $excludedPaths, array $patterns): bool
    {
        return $path === $registry
            || isset($excludedPaths[''])
            || $this->hasExcludedPrefix($path, $excludedPaths, $patterns);
    }

    /**
     * @param array<string, bool> $excludedPaths
     * @param list<string> $patterns
     */
    private function hasExcludedPrefix(string $path, array $excludedPaths, array $patterns): bool
    {
        $prefix = '';
        foreach (explode('/', $path) as $component) {
            $prefix = $prefix === '' ? $component : $prefix . '/' . $component;
            if ($this->matchesExclusion($prefix, $excludedPaths, $patterns)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, bool> $excludedPaths
     * @param list<string> $patterns
     */
    private function matchesExclusion(string $prefix, array $excludedPaths, array $patterns): bool
    {
        if (isset($excludedPaths[$prefix])) {
            return true;
        }

        return $this->matchesPattern($prefix, $patterns);
    }

    /** @param list<string> $patterns */
    private function matchesPattern(string $prefix, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            $match = preg_match($pattern, $prefix);
            if ($match === false) {
                throw new RuntimeException('Exclusion pattern matching failed.');
            }
            if ($match === 1) {
                return true;
            }
        }

        return false;
    }

    private function globRegex(string $glob): string
    {
        $regex = '';
        $length = strlen($glob);
        for ($i = 0; $i < $length; ++$i) {
            $character = $glob[$i];
            if ($character === '*') {
                $i = $this->appendStar($glob, $i, $regex);

                continue;
            }
            if ($character === '?') {
                $regex .= '[^/]';

                continue;
            }
            $regex .= preg_quote($character, '~');
        }

        return '~^' . $regex . '$~Du';
    }

    private function appendStar(string $glob, int $i, string &$regex): int
    {
        if (($glob[$i + 1] ?? '') !== '*') {
            $regex .= '[^/]*';

            return $i;
        }

        return $this->appendDoubleStar($glob, $i + 1, $regex);
    }

    private function appendDoubleStar(string $glob, int $i, string &$regex): int
    {
        if (($glob[$i + 1] ?? '') === '/') {
            $regex .= '(?:.*/)?';

            return $i + 1;
        }

        $regex .= '.*';

        return $i;
    }

    /**
     * @param array<string, bool> $seen
     * @param list<array{string, bool}> $stack
     */
    private function processDirectory(string $path, array &$seen, array &$stack, int $entries): void
    {
        if (isset($seen[$path])) {
            return;
        }
        $seen[$path] = true;
        $remaining = $this->maxEntries - $entries - count($stack);
        if ($remaining < 0) {
            throw new InputLimitException('Discovery entry limit exceeded.');
        }
        $children = $this->filesystem->children($path, $remaining);
        if (count($children) > $remaining) {
            throw new InputLimitException('Discovery entry limit exceeded.');
        }
        sort($children, SORT_STRING);
        foreach ($children as $child) {
            $stack[] = [$this->childPath($path, $child), false];
        }
    }

    private function childPath(string $path, string $child): string
    {
        if ($child === '' || str_contains($child, '/')) {
            throw new RuntimeException('Invalid directory entry.');
        }
        $next = $path === '' ? $child : $path . '/' . $child;
        $this->validatePath($next);
        return $next;
    }

    /**
     * @param array{type: string, size: int} $entry
     * @param array<string, bool> $seen
     * @param list<string> $files
     */
    private function processFile(
        string $path,
        bool $explicit,
        array $entry,
        array &$seen,
        array &$files,
        int &$total,
    ): void {
        if ($entry['type'] !== 'file') {
            throw new RuntimeException('Unsafe source entry.');
        }
        if (!str_ends_with($path, '.php')) {
            if ($explicit) {
                throw new RuntimeException('Unsupported source extension.');
            }
            return;
        }
        if (isset($seen[$path])) {
            return;
        }
        $seen[$path] = true;
        $this->validateFileLimits($entry['size'], $total, count($files));
        $total += $entry['size'];
        $files[] = $path;
    }

    private function validateFileLimits(int $size, int $total, int $count): void
    {
        if (
            $size < 0 || $size > $this->maxFileBytes
            || $size > $this->maxTotalBytes - $total || $count >= $this->maxFiles
        ) {
            throw new InputLimitException('Source input limit exceeded.');
        }
    }

    private function validatePath(string $path): void
    {
        if (!RelativePathPolicy::isValid($path, allowRoot: true)) {
            throw new RuntimeException('Invalid discovery path.');
        }
    }
}
