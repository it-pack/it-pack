<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use InvalidArgumentException;
use ItPack\ConfigureIt\Core\ConfigurationDocumentFactory;
use ItPack\ConfigureIt\Core\ConfigurationPipeline;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

#[CoversClass(ConfigurationResolver::class)]
final class ConfigurationResolverTest extends TestCase
{
    private function resolver(): ConfigurationResolver
    {
        return new ConfigurationResolver(
            new ConfigurationJsonDecoder(new Validator()),
            new ConfigurationDocumentFactory(),
            new ConfigurationPipeline(),
        );
    }

    public function testResolvesWithDefaultsWhenNoFile(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-resolver-' . bin2hex(random_bytes(8));
        mkdir($root, 0o700, true);
        try {
            $result = $this->resolver()->resolve($root, null);
            self::assertArrayHasKey('values', $result);
            self::assertArrayHasKey('origins', $result);
            self::assertSame(1, $result['values']['version']);
            self::assertSame([$root . '/src'], $result['values']['paths']);
            self::assertSame([], $result['values']['exclude']);
            self::assertSame(1, $result['values']['minOccurrences']);
            self::assertSame(['fqcn' => false], $result['values']['promotion']);
            self::assertSame(
                ['format' => 'text', 'includeSourceDetails' => false, 'maxFindings' => 10000,
                    'maxReportBytes' => 10485760, 'maxDiagnostics' => 1000, 'maxRecorderEvents' => 10000],
                $result['values']['output'],
            );
            self::assertSame(['syntax' => false], $result['values']['verification']);
            self::assertSame(['enabled' => false, 'path' => null], $result['values']['semconv']);
            self::assertSame('default', $result['origins']['version']);
            self::assertSame('default', $result['origins']['paths']);
        } finally {
            $files = glob($root . '/*');
            if ($files !== false) {
                foreach ($files as $file) {
                    is_dir($file) ? @rmdir($file) : @unlink($file);
                }
            }
            @rmdir($root);
        }
    }

    public function testRejectsRelativeDirectory(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->resolver()->resolve('relative/path', null);
    }

    public function testResolvesWithExplicitFile(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-resolver-file-' . bin2hex(random_bytes(8));
        mkdir($root, 0o700, true);
        try {
            $configJson = '{"version":1,"paths":["lib"],"exclude":[],"minOccurrences":3,'
            . '"promotion":{"fqcn":false},"output":{"format":"text","includeSourceDetails":false},'
            . '"verification":{"syntax":false},"semconv":{"enabled":false,"path":null}}';
            file_put_contents($root . '/disenchant.json', $configJson);
            $result = $this->resolver()->resolve($root, null);
            self::assertSame([$root . '/lib'], $result['values']['paths']);
            self::assertSame(3, $result['values']['minOccurrences']);
        } finally {
            @unlink($root . '/disenchant.json');
            @rmdir($root);
        }
    }

    public function testResolvesWithCliPathsAndExcludes(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-resolver-cli-' . bin2hex(random_bytes(8));
        mkdir($root, 0o700, true);
        try {
            $result = $this->resolver()->resolve($root, null, [], ['custom/src'], ['vendor']);
            self::assertSame([$root . '/custom/src'], $result['values']['paths']);
            self::assertSame(['vendor'], $result['values']['exclude']);
        } finally {
            @rmdir($root);
        }
    }

    public function testRejectsInvalidEnvironmentMinOccurrences(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->resolver()->resolve('/tmp', null, ['DISENCHANT_MIN_OCCURRENCES' => 'abc']);
    }

    public function testRejectsInvalidEnvironmentVerifySyntax(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->resolver()->resolve('/tmp', null, ['DISENCHANT_VERIFY_SYNTAX' => 'maybe']);
    }

    public function testRejectsUnknownEnvironmentKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->resolver()->resolve('/tmp', null, ['UNKNOWN_KEY' => 'value']);
    }

    public function testMissingFileReturnsDefaults(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-resolver-missing-' . bin2hex(random_bytes(8));
        mkdir($root, 0o700, true);
        try {
            $result = $this->resolver()->resolve($root, null);
            self::assertSame([$root . '/src'], $result['values']['paths']);
        } finally {
            @rmdir($root);
        }
    }

    public function testExplicitMissingFileThrows(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-resolver-explicit-missing-' . bin2hex(random_bytes(8));
        mkdir($root, 0o700, true);
        try {
            $this->expectException(RuntimeException::class);
            $this->resolver()->resolve($root, 'nonexistent.json');
        } finally {
            @rmdir($root);
        }
    }

    public function testRejectsInvalidFilePath(): void
    {
        $this->expectException(RuntimeException::class);
        $this->resolver()->resolve('/tmp', 'bad://path.json');
    }

    public function testRejectsNonJsonExtension(): void
    {
        $this->expectException(RuntimeException::class);
        $this->resolver()->resolve('/tmp', 'config.txt');
    }

    public function testPathListNormalizesRelativePaths(): void
    {
        $reflection = new ReflectionClass(ConfigurationResolver::class);
        $method = $reflection->getMethod('pathList');

        $resolver = $this->resolver();

        $result = $method->invoke($resolver, ['src', 'tests'], '/project', true);
        self::assertSame(['/project/src', '/project/tests'], $result);
    }

    public function testPathListRejectsTraversal(): void
    {
        $reflection = new ReflectionClass(ConfigurationResolver::class);
        $method = $reflection->getMethod('pathList');

        $resolver = $this->resolver();

        $this->expectException(InvalidArgumentException::class);
        $method->invoke($resolver, ['../secret'], '/project', true);
    }

    public function testPathListRejectsControlCharacters(): void
    {
        $reflection = new ReflectionClass(ConfigurationResolver::class);
        $method = $reflection->getMethod('pathList');

        $resolver = $this->resolver();

        $this->expectException(InvalidArgumentException::class);
        $method->invoke($resolver, ["src\x00"], '/project', true);
    }

    public function testPathListRejectsBackslashAndColon(): void
    {
        $reflection = new ReflectionClass(ConfigurationResolver::class);
        $method = $reflection->getMethod('pathList');

        $resolver = $this->resolver();

        $this->expectException(InvalidArgumentException::class);
        $method->invoke($resolver, ['src\\file'], '/project', true);
        $this->expectException(InvalidArgumentException::class);
        $method->invoke($resolver, ['src:file'], '/project', true);
    }

    public function testPathListAllowsExactByteLimit(): void
    {
        $reflection = new ReflectionClass(ConfigurationResolver::class);
        $method = $reflection->getMethod('pathList');

        $resolver = $this->resolver();

        // 4095 chars + leading '/' = 4096 total (exactly at limit)
        $path = str_repeat('a', 4095);
        $result = $method->invoke($resolver, [$path], '/', true);
        self::assertSame(['/' . $path], $result);
    }

    public function testPathListRejectsPathOverByteLimit(): void
    {
        $reflection = new ReflectionClass(ConfigurationResolver::class);
        $method = $reflection->getMethod('pathList');

        $resolver = $this->resolver();

        $this->expectException(InvalidArgumentException::class);
        $method->invoke($resolver, [str_repeat('a', 4096)], '/', true);
    }

    public function testValidEnvironmentMinOccurrences(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-resolver-env-' . bin2hex(random_bytes(8));
        mkdir($root, 0o700, true);
        try {
            $result = $this->resolver()->resolve($root, null, ['DISENCHANT_MIN_OCCURRENCES' => '7']);
            self::assertSame(7, $result['values']['minOccurrences']);
            self::assertSame('environment', $result['origins']['minOccurrences']);
        } finally {
            @rmdir($root);
        }
    }

    public function testValidEnvironmentVerifySyntax(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-resolver-env-verify-' . bin2hex(random_bytes(8));
        mkdir($root, 0o700, true);
        try {
            $result = $this->resolver()->resolve($root, null, ['DISENCHANT_VERIFY_SYNTAX' => 'true']);
            self::assertIsArray($result['values']);
            self::assertIsArray($result['values']['verification']);
            self::assertSame(true, $result['values']['verification']['syntax']);
        } finally {
            @rmdir($root);
        }
    }

    public function testSemconvPathIsNormalized(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-resolver-semconv-' . bin2hex(random_bytes(8));
        mkdir($root, 0o700, true);
        try {
            $configJson = '{"version":1,"semconv":{"path":"registry.json"}}';
            file_put_contents($root . '/disenchant.json', $configJson);
            $result = $this->resolver()->resolve($root, null);
            self::assertIsArray($result['values']);
            self::assertIsArray($result['values']['semconv']);
            self::assertSame($root . '/registry.json', $result['values']['semconv']['path']);
        } finally {
            @unlink($root . '/disenchant.json');
            @rmdir($root);
        }
    }

    public function testPathListWithEmptyArray(): void
    {
        $reflection = new ReflectionClass(ConfigurationResolver::class);
        $method = $reflection->getMethod('pathList');
        $resolver = $this->resolver();
        $result = $method->invoke($resolver, [], '/project', true);
        self::assertSame([], $result);
    }

    public function testPathListRejectsNonList(): void
    {
        $reflection = new ReflectionClass(ConfigurationResolver::class);
        $method = $reflection->getMethod('pathList');
        $resolver = $this->resolver();
        $this->expectException(InvalidArgumentException::class);
        $method->invoke($resolver, 'not-an-array', '/project', true);
    }

    public function testPathListRejectsOverLimitItems(): void
    {
        $reflection = new ReflectionClass(ConfigurationResolver::class);
        $method = $reflection->getMethod('pathList');
        $resolver = $this->resolver();
        $this->expectException(InvalidArgumentException::class);
        $method->invoke($resolver, array_fill(0, 1001, 'a'), '/project', true);
    }

    public function testRejectsNonDirectory(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-resolver-notdir-' . bin2hex(random_bytes(8));
        file_put_contents($root, 'not a directory');
        try {
            $this->expectException(RuntimeException::class);
            $this->resolver()->resolve($root, null);
        } finally {
            @unlink($root);
        }
    }

    public function testRejectsOversizedJsonFile(): void
    {
        $root = sys_get_temp_dir() . '/disenchant-resolver-oversized-' . bin2hex(random_bytes(8));
        mkdir($root, 0o700, true);
        try {
            $oversized = str_repeat(' ', 262145) . '{}';
            file_put_contents($root . '/disenchant.json', $oversized);
            $this->expectException(RuntimeException::class);
            $this->resolver()->resolve($root, null);
        } finally {
            @unlink($root . '/disenchant.json');
            @rmdir($root);
        }
    }
}
