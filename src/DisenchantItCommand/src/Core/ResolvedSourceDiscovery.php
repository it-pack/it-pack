<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Core;

use ItPack\DisenchantItCommand\Contract\PathException as RuntimeException;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Contract\SourceDiscoveryInterface;

final readonly class ResolvedSourceDiscovery implements ResolvedSourceDiscoveryInterface
{
    public function __construct(private SourceDiscoveryInterface $discovery)
    {
    }

    public function discover(
        array $configuration,
        string $root,
        string $invocationDirectory,
        string $configurationDirectory,
    ): array {
        $root = $this->absolute($root);
        $invocationDirectory = $this->absolute($invocationDirectory);
        $configurationDirectory = $this->absolute($configurationDirectory);
        $values = $configuration['values'];
        $paths = $values['paths'] ?? null;
        $exclusions = $values['exclude'] ?? null;
        if (!is_array($paths) || !array_is_list($paths) || !is_array($exclusions) || !array_is_list($exclusions)) {
            throw new RuntimeException('Invalid discovery configuration.');
        }
        $origin = $configuration['origins']['exclude'] ?? 'default';
        if (!in_array($origin, ['default', 'file', 'cli'], true)) {
            throw new RuntimeException('Invalid exclusion origin.');
        }
        $base = $origin === 'file' ? $configurationDirectory : $invocationDirectory;
        $relativePaths = [];
        foreach ($paths as $path) {
            if (!is_string($path)) {
                throw new RuntimeException('Invalid discovery configuration.');
            }
            $relativePaths[] = $this->relative($root, $path);
        }
        $relativeExclusions = [];
        foreach ($exclusions as $exclusion) {
            if (!is_string($exclusion) || $exclusion === '') {
                throw new RuntimeException('Invalid discovery configuration.');
            }
            $relativeExclusions[] = $this->relative(
                $root,
                str_starts_with($exclusion, '/') ? $exclusion : rtrim($base, '/') . '/' . $exclusion,
            );
        }
        $semconv = $values['semconv'] ?? null;
        if (!is_array($semconv)) {
            throw new RuntimeException('Invalid discovery configuration.');
        }
        $registry = $semconv['path'] ?? null;
        if ($registry !== null && !is_string($registry)) {
            throw new RuntimeException('Invalid discovery configuration.');
        }

        return $this->discovery->discover(
            $relativePaths,
            $relativeExclusions,
            $registry === null ? null : $this->relative($root, $registry),
        );
    }

    private function relative(string $root, string $path): string
    {
        $path = $this->absolute($path);
        if ($path === $root) {
            return '';
        }
        $prefix = $root === '/' ? '/' : $root . '/';
        if (!str_starts_with($path, $prefix)) {
            throw new RuntimeException('Discovery path is outside the pinned root.');
        }

        return substr($path, strlen($prefix));
    }

    private function absolute(string $path): string
    {
        if (
            $path === '' || !str_starts_with($path, '/') || strlen($path) > 4096
            || str_contains($path, '\\') || str_contains($path, ':')
            || preg_match('//u', $path) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $path) === 1
        ) {
            throw new RuntimeException('Invalid discovery path.');
        }
        $path = rtrim($path, '/');
        $path = $path === '' ? '/' : $path;

        $components = [];
        foreach (explode('/', substr($path, 1)) as $component) {
            if ($component === '.') {
                continue;
            }
            if ($component === '..' || ($component === '' && $path !== '/')) {
                throw new RuntimeException('Invalid discovery path.');
            }
            if ($component !== '') {
                $components[] = $component;
            }
        }

        return '/' . implode('/', $components);
    }
}
