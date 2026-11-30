<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use ItPack\DisenchantItCommand\Contract\PathException as RuntimeException;
use ItPack\DisenchantItCommand\Contract\SourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Core\ResolvedSourceDiscovery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException as PhpRuntimeException;

#[CoversClass(ResolvedSourceDiscovery::class)]
final class ResolvedSourceDiscoveryTest extends TestCase
{
    /** @return MockObject&SourceDiscoveryInterface */
    private function discovery(): MockObject
    {
        return $this->createMock(SourceDiscoveryInterface::class);
    }

    public function testDiscoversPathsRelativeToPinnedRoot(): void
    {
        $wrapped = $this->discovery();
        $wrapped->expects($this->once())->method('discover')
            ->with(['src/a.php'], [], null)
            ->willReturn(['src/a.php']);
        $wrapped->method('discover')->willReturn(['src/a.php']);

        $resolved = new ResolvedSourceDiscovery($wrapped);
        $result = $resolved->discover(
            ['values' => ['paths' => ['/root/src/a.php'], 'exclude' => [], 'semconv' => []],
            'origins' => []],
            '/root',
            '/root',
            '/root',
        );

        self::assertSame(['src/a.php'], $result);
    }

    public function testRejectsInvalidExclusionOrigin(): void
    {
        $wrapped = $this->discovery();
        $resolved = new ResolvedSourceDiscovery($wrapped);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid exclusion origin.');
        $resolved->discover(
            ['values' => ['paths' => ['/root/src/a.php'], 'exclude' => [], 'semconv' => []],
            'origins' => ['exclude' => 'unknown']],
            '/root',
            '/root',
            '/root',
        );
    }

    public function testRejectsPathOutsidePinnedRoot(): void
    {
        $wrapped = $this->discovery();
        $wrapped->expects($this->never())->method('discover');
        $resolved = new ResolvedSourceDiscovery($wrapped);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Discovery path is outside the pinned root.');
        $resolved->discover(
            ['values' => ['paths' => ['/other/src/a.php'], 'exclude' => [], 'semconv' => []],
            'origins' => []],
            '/root',
            '/root',
            '/root',
        );
    }

    public function testFileExclusionsUseConfigurationDirectoryAsBase(): void
    {
        $wrapped = $this->discovery();
        $wrapped->method('discover')->willReturnCallback(
            static function (array $paths, array $exclusions, ?string $registry): array {
                if ($exclusions !== ['config/skip']) {
                    throw new PhpRuntimeException('Unexpected exclusions: ' . json_encode($exclusions));
                }

                return ['src/a.php'];
            },
        );

        $resolved = new ResolvedSourceDiscovery($wrapped);
        $result = $resolved->discover(
            ['values' => ['paths' => ['/root/src/a.php'], 'exclude' => ['/root/config/skip'], 'semconv' => []],
            'origins' => ['exclude' => 'file']],
            '/root',
            '/root',
            '/root/config',
        );

        self::assertSame(['src/a.php'], $result);
    }

    public function testCliExclusionsUseInvocationDirectoryAsBase(): void
    {
        $wrapped = $this->discovery();
        $wrapped->method('discover')->willReturnCallback(
            static function (array $paths, array $exclusions, ?string $registry): array {
                if ($exclusions !== ['config/skip']) {
                    throw new PhpRuntimeException('Unexpected exclusions: ' . json_encode($exclusions));
                }

                return ['src/a.php'];
            },
        );

        $resolved = new ResolvedSourceDiscovery($wrapped);
        $result = $resolved->discover(
            ['values' => ['paths' => ['/root/src/a.php'], 'exclude' => ['/root/config/skip'], 'semconv' => []],
            'origins' => ['exclude' => 'cli']],
            '/root',
            '/root',
            '/root/config',
        );

        self::assertSame(['src/a.php'], $result);
    }

    public function testSemconvRegistryIsPassedThrough(): void
    {
        $wrapped = $this->discovery();
        $wrapped->expects($this->once())->method('discover')
            ->with(['src/a.php'], [], 'config/registry.json')
            ->willReturn(['src/a.php']);

        $resolved = new ResolvedSourceDiscovery($wrapped);
        $result = $resolved->discover(
            [
                'values' => [
                    'paths' => [
                        '/root/src/a.php',
                    ],
                    'exclude' => [],
                    'semconv' => [
                        'path' => '/root/config/registry.json',
                    ],
                ],
            'origins' => []],
            '/root',
            '/root',
            '/root',
        );

        self::assertSame(['src/a.php'], $result);
    }

    public function testRejectsNonArrayPaths(): void
    {
        $wrapped = $this->discovery();
        $wrapped->expects($this->never())->method('discover');
        $resolved = new ResolvedSourceDiscovery($wrapped);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid discovery configuration.');
        $resolved->discover(
            ['values' => ['paths' => 'not-an-array', 'exclude' => [], 'semconv' => []],
            'origins' => []],
            '/root',
            '/root',
            '/root',
        );
    }

    public function testRejectsEmptyRoot(): void
    {
        $wrapped = $this->discovery();
        $resolved = new ResolvedSourceDiscovery($wrapped);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid discovery path.');
        $resolved->discover(
            ['values' => ['paths' => ['/root/src/a.php'], 'exclude' => [], 'semconv' => []],
            'origins' => []],
            '',
            '/root',
            '/root',
        );
    }
}
