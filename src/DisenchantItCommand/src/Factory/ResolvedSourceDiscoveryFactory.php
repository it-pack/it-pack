<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Factory;

use Closure;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Contract\SourceLimits;
use ItPack\DisenchantItCommand\ValueObject\ConfigurationLimits;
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
        $this->assertValidRoot($root);
        $this->assertNoSymlinkComponents($root);
        $canonical = $this->canonicalRoot($root);

        return ($this->builder)($canonical, $maxFiles, $maxFileBytes, $maxTotalBytes, $maxEntries);
    }

    private function assertValidRoot(string $root): void
    {
        $this->assertRootPrefix($root);
        $this->assertRootChars($root);
        $this->assertRootEncoding($root);
    }

    private function assertRootPrefix(string $root): void
    {
        if ($root === '' || $root[0] !== '/' || strlen($root) > ConfigurationLimits::PATH_MAX_BYTES) {
            throw new RuntimeException('Invalid discovery root.');
        }
    }

    private function assertRootChars(string $root): void
    {
        if (str_contains($root, '\\') || str_contains($root, ':')) {
            throw new RuntimeException('Invalid discovery root.');
        }
    }

    private function assertRootEncoding(string $root): void
    {
        if (preg_match('//u', $root) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $root) === 1) {
            throw new RuntimeException('Invalid discovery root.');
        }
    }

    private function assertNoSymlinkComponents(string $root): void
    {
        $current = '';
        foreach (explode('/', ltrim($root, '/')) as $component) {
            $current = $this->checkRootComponent($root, $current, $component);
        }
    }

    private function checkRootComponent(string $root, string $current, string $component): string
    {
        if ($root === '/' && $component === '') {
            return $current;
        }
        if (in_array($component, ['', '.', '..'], true)) {
            throw new RuntimeException('Invalid discovery root.');
        }
        $current .= '/' . $component;
        clearstatcache(true, $current);
        if (is_link($current)) {
            throw new RuntimeException('Symlink in discovery root.');
        }

        return $current;
    }

    private function canonicalRoot(string $root): string
    {
        $canonical = realpath($root);
        if ($canonical === false || $canonical !== $root || !is_dir($root) || !is_readable($root)) {
            throw new RuntimeException('Discovery root must be a canonical readable directory.');
        }

        return $canonical;
    }
}
