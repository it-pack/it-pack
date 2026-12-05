<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use Closure;
use ItPack\DisenchantItCommand\Contract\DiscoveryFilesystemInterface;
use ItPack\DisenchantItCommand\Contract\InputLimitException;
use ItPack\DisenchantItCommand\Contract\PathException as RuntimeException;
use ItPack\DisenchantItCommand\ValueObject\RelativePathPolicy;
use Symfony\Component\Finder\Exception\DirectoryNotFoundException;
use Symfony\Component\Finder\Finder;

final readonly class FinderDiscoveryFilesystem implements DiscoveryFilesystemInterface
{
    private string $root;

    private RootIdentity $rootIdentity;

    /** @param Closure(): Finder $finderFactory */
    public function __construct(string $root, private Closure $finderFactory)
    {
        $this->root = $this->canonicalRoot($root);
        clearstatcache(true, $this->root);
        $stat = $this->rootStat($this->root);
        $this->rootIdentity = new RootIdentity($stat['dev'], $stat['ino']);
    }

    /**
     * @return array{type: 'directory'|'file'|'other'|'symlink', size: int}
     */
    public function inspect(string $path): array
    {
        $absolute = $this->resolve($path);
        clearstatcache(true, $absolute);
        if (is_link($absolute)) {
            return ['type' => 'symlink', 'size' => 0];
        }
        if (!is_readable($absolute)) {
            throw new RuntimeException('Source entry is unreadable.');
        }

        return $this->inspectEntry($absolute);
    }

    public function registrySize(string $path): ?int
    {
        $absolute = $this->resolve($path, true);
        clearstatcache(true, $absolute);
        if (!file_exists($absolute) && !is_link($absolute)) {
            return null;
        }
        $entry = $this->inspect($path);
        if ($entry['type'] !== 'file') {
            throw new RuntimeException('Invalid registry destination.');
        }
        return $entry['size'];
    }

    public function children(string $path, int $maximum): array
    {
        $this->assertDirectory($path, $maximum);
        $absolute = $this->resolve($path);
        try {
            return $this->collectChildren($absolute, $maximum);
        } catch (DirectoryNotFoundException $directoryNotFoundException) {
            throw new RuntimeException('Cannot enumerate discovery directory.', 0, $directoryNotFoundException);
        }
    }

    private function canonicalRoot(string $root): string
    {
        $canonical = realpath($root);
        if ($canonical === false || $canonical !== $root || !is_dir($canonical) || !is_readable($canonical)) {
            throw new RuntimeException('Invalid discovery root.');
        }

        return $canonical;
    }

    /** @return array{dev: int, ino: int} */
    private function rootStat(string $canonical): array
    {
        $stat = @lstat($canonical);
        if ($stat === false || ($stat['mode'] & 0o170000) !== 0o040000) {
            throw new RuntimeException('Invalid discovery root.');
        }

        return ['dev' => $stat['dev'], 'ino' => $stat['ino']];
    }

    /** @return array{type: 'directory'|'file'|'other'|'symlink', size: int} */
    private function inspectEntry(string $absolute): array
    {
        if (is_dir($absolute)) {
            return ['type' => 'directory', 'size' => 0];
        }
        if (!is_file($absolute)) {
            return ['type' => 'other', 'size' => 0];
        }

        return ['type' => 'file', 'size' => $this->fileSize($absolute)];
    }

    private function fileSize(string $absolute): int
    {
        $size = filesize($absolute);
        if ($size === false) {
            throw new RuntimeException('Cannot inspect source entry.');
        }

        return $size;
    }

    private function assertDirectory(string $path, int $maximum): void
    {
        if ($maximum < 0 || $this->inspect($path)['type'] !== 'directory') {
            throw new RuntimeException('Invalid discovery directory.');
        }
    }

    /** @return list<string> */
    private function collectChildren(string $absolute, int $maximum): array
    {
        $children = [];
        $finder = ($this->finderFactory)()->in($absolute)->depth('== 0')->ignoreDotFiles(false)->ignoreVCS(false);
        foreach ($finder as $entry) {
            if (count($children) >= $maximum) {
                throw new InputLimitException('Discovery entry limit exceeded.');
            }
            $children[] = $entry->getFilename();
        }

        return $children;
    }

    private function resolve(string $path, bool $allowMissingFinal = false): string
    {
        if (!RelativePathPolicy::isValid($path, allowRoot: true)) {
            throw new RuntimeException('Invalid discovery path.');
        }
        $this->rootIdentity->assertUnchanged($this->root, 'Unsafe discovery root.');
        $current = $this->root;
        $components = $path === '' ? [] : explode('/', $path);
        $lastIndex = count($components) - 1;
        foreach ($components as $index => $component) {
            $current = $this->resolveComponent($current, $component, $index, $lastIndex, $allowMissingFinal);
        }

        return $current;
    }

    private function resolveComponent(
        string $current,
        string $component,
        int $index,
        int $lastIndex,
        bool $allowMissingFinal,
    ): string {
        $current .= '/' . $component;
        clearstatcache(true, $current);
        $final = $index === $lastIndex;
        if (is_link($current)) {
            return $this->resolveLink($current, $final, $allowMissingFinal);
        }
        $canonical = realpath($current);
        if ($canonical === false) {
            return $this->resolveMissing($current, $final, $allowMissingFinal);
        }
        $this->assertWithinRoot($canonical);
        $this->assertReadableDirectory($canonical, $final);

        return $canonical;
    }

    private function resolveLink(string $current, bool $final, bool $allowMissingFinal): string
    {
        if ($final && !$allowMissingFinal) {
            return $current;
        }

        throw new RuntimeException('Symlink in discovery path.');
    }

    private function resolveMissing(string $current, bool $final, bool $allowMissingFinal): string
    {
        if ($final && $allowMissingFinal && !file_exists($current)) {
            return $current;
        }

        throw new RuntimeException('Discovery path is missing or inaccessible.');
    }

    private function assertWithinRoot(string $canonical): void
    {
        if ($canonical !== $this->root && !str_starts_with($canonical, rtrim($this->root, '/') . '/')) {
            throw new RuntimeException('Discovery path escapes root.');
        }
    }

    private function assertReadableDirectory(string $canonical, bool $final): void
    {
        if (!$final && (!is_dir($canonical) || !is_readable($canonical))) {
            throw new RuntimeException('Discovery directory is unreadable.');
        }
    }
}
