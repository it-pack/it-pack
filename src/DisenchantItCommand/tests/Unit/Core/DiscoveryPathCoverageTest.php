<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Codeception\Attribute\DataProvider;
use ItPack\DisenchantItCommand\Contract\PathException;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Contract\SourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Core\ResolvedSourceDiscovery;
use ItPack\DisenchantItCommand\Factory\ResolvedSourceDiscoveryFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ResolvedSourceDiscovery::class)]
#[CoversClass(ResolvedSourceDiscoveryFactory::class)]
final class DiscoveryPathCoverageTest extends TestCase
{
    public function testRootAndDotComponentsAreNormalizedBeforeDiscovery(): void
    {
        $wrapped = $this->createMock(SourceDiscoveryInterface::class);
        $wrapped->expects($this->once())->method('discover')->with(['', 'src'], [], null)->willReturn(['src/a.php']);
        $result = new ResolvedSourceDiscovery($wrapped)->discover(
            ['values' => ['paths' => ['/root/.', '/root/./src'], 'exclude' => [], 'semconv' => []], 'origins' => []],
            '/root',
            '/root',
            '/root',
        );
        self::assertSame(['src/a.php'], $result);
    }

    #[DataProvider('invalidPaths')]
    public function testRejectsUnsafeDiscoveryPaths(string $path): void
    {
        $wrapped = $this->createMock(SourceDiscoveryInterface::class);
        $wrapped->expects($this->never())->method('discover');
        $this->expectException(PathException::class);
        new ResolvedSourceDiscovery($wrapped)->discover(
            ['values' => ['paths' => [$path], 'exclude' => [], 'semconv' => []], 'origins' => []],
            '/root',
            '/root',
            '/root',
        );
    }

    /** @return array<string, array{string}> */
    public static function invalidPaths(): array
    {
        return [
            'backslash' => ['/root/a\\b'],
            'colon' => ['/root/a:b'],
            'invalid utf8' => ["/root/\xff"],
            'control' => ["/root/a\n"],
            'parent' => ['/root/../outside'],
            'empty component' => ['/root//src'],
        ];
    }

    public function testFactoryAcceptsFilesystemRoot(): void
    {
        $expected = self::createStub(ResolvedSourceDiscoveryInterface::class);
        self::assertInstanceOf(ResolvedSourceDiscoveryInterface::class, $expected);
        $factory = new ResolvedSourceDiscoveryFactory(
            static function (
                string $canonical,
                int $maxFiles,
                int $maxFileBytes,
                int $maxTotalBytes,
                int $maxEntries,
            ) use ($expected): ResolvedSourceDiscoveryInterface {
                self::assertSame('/', $canonical);
                return $expected;
            },
        );
        self::assertSame($expected, $factory->build('/'));
    }

    #[DataProvider('invalidRoots')]
    public function testFactoryRejectsInvalidRoots(string $root): void
    {
        $factory = new ResolvedSourceDiscoveryFactory(
            static function (
                string $canonical,
                int $maxFiles,
                int $maxFileBytes,
                int $maxTotalBytes,
                int $maxEntries,
            ): ResolvedSourceDiscoveryInterface {
                self::fail('Builder should not be called for invalid root');
            },
        );
        $this->expectException(RuntimeException::class);
        $factory->build($root);
    }

    /** @return array<string, array{string}> */
    public static function invalidRoots(): array
    {
        return ['invalid utf8' => ["/tmp/\xff"], 'missing directory' => ['/missing-' . bin2hex(random_bytes(8))]];
    }
}
