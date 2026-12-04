<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Core;

use ItPack\DisenchantItCommand\Contract\PathException as RuntimeException;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Contract\SourceDiscoveryInterface;
use ItPack\DisenchantItCommand\ValueObject\ConfigurationLimits;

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
        $paths = $this->stringList($this->value($values, 'paths'));
        $exclusions = $this->stringList($this->value($values, 'exclude'));
        $base = $this->exclusionBase($configuration, $invocationDirectory, $configurationDirectory);
        $semconv = $this->semconv($values);

        return $this->discovery->discover(
            $this->relativeAll($root, $paths),
            $this->relativeExclusions($root, $exclusions, $base),
            $this->registryPath($root, $semconv),
        );
    }

    /** @param array<string, mixed> $values */
    private function value(array $values, string $key): mixed
    {
        return $values[$key] ?? null;
    }

    /** @return array<mixed> */
    private function stringList(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new RuntimeException('Invalid discovery configuration.');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function exclusionBase(
        array $configuration,
        string $invocationDirectory,
        string $configurationDirectory,
    ): string {
        $origin = $this->origin($configuration);
        if (!in_array($origin, ['default', 'file', 'cli'], true)) {
            throw new RuntimeException('Invalid exclusion origin.');
        }

        return $origin === 'file' ? $configurationDirectory : $invocationDirectory;
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function origin(array $configuration): mixed
    {
        /** @var array<string, mixed> $origins */
        $origins = $configuration['origins'];

        return $origins['exclude'] ?? 'default';
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function semconv(array $values): array
    {
        $semconv = $this->value($values, 'semconv');
        if (!is_array($semconv)) {
            throw new RuntimeException('Invalid discovery configuration.');
        }
        /** @var array<string, mixed> $semconv */

        return $semconv;
    }

    /**
     * @param array<mixed> $paths
     * @return list<string>
     */
    private function relativeAll(string $root, array $paths): array
    {
        $result = [];
        foreach ($paths as $path) {
            if (!is_string($path)) {
                throw new RuntimeException('Invalid discovery configuration.');
            }
            $result[] = $this->relative($root, $path);
        }

        return $result;
    }

    /**
     * @param array<mixed> $exclusions
     * @return list<string>
     */
    private function relativeExclusions(string $root, array $exclusions, string $base): array
    {
        $result = [];
        foreach ($exclusions as $exclusion) {
            $result[] = $this->relative($root, $this->exclusionPath($exclusion, $base));
        }

        return $result;
    }

    private function exclusionPath(mixed $exclusion, string $base): string
    {
        if (!is_string($exclusion) || $exclusion === '') {
            throw new RuntimeException('Invalid discovery configuration.');
        }

        return str_starts_with($exclusion, '/') ? $exclusion : rtrim($base, '/') . '/' . $exclusion;
    }

    /** @param array<string, mixed> $semconv */
    private function registryPath(string $root, array $semconv): ?string
    {
        $registry = $this->value($semconv, 'path');
        if ($registry !== null && !is_string($registry)) {
            throw new RuntimeException('Invalid discovery configuration.');
        }

        return $registry === null ? null : $this->relative($root, $registry);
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
        $this->assertValidAbsolutePath($path);
        $path = $this->normalizeRoot($path);

        return '/' . implode('/', $this->components($path));
    }

    private function assertValidAbsolutePath(string $path): void
    {
        $this->assertAbsolutePathPrefix($path);
        $this->assertAbsolutePathChars($path);
        $this->assertAbsolutePathEncoding($path);
    }

    private function assertAbsolutePathPrefix(string $path): void
    {
        if ($path === '' || !str_starts_with($path, '/') || strlen($path) > ConfigurationLimits::PATH_MAX_BYTES) {
            throw new RuntimeException('Invalid discovery path.');
        }
    }

    private function assertAbsolutePathChars(string $path): void
    {
        if (str_contains($path, '\\') || str_contains($path, ':')) {
            throw new RuntimeException('Invalid discovery path.');
        }
    }

    private function assertAbsolutePathEncoding(string $path): void
    {
        if (preg_match('//u', $path) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            throw new RuntimeException('Invalid discovery path.');
        }
    }

    private function normalizeRoot(string $path): string
    {
        $path = rtrim($path, '/');

        return $path === '' ? '/' : $path;
    }

    /** @return list<string> */
    private function components(string $path): array
    {
        $components = [];
        foreach (explode('/', substr($path, 1)) as $component) {
            if ($component === '.') {
                continue;
            }
            $this->assertNotParent($component, $path);
            if ($component !== '') {
                $components[] = $component;
            }
        }

        return $components;
    }

    private function assertNotParent(string $component, string $path): void
    {
        if ($component === '..' || ($component === '' && $path !== '/')) {
            throw new RuntimeException('Invalid discovery path.');
        }
    }
}
