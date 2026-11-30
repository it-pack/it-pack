<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use ItPack\DisenchantItCommand\Contract\DiscoveryFilesystemInterface;
use ItPack\DisenchantItCommand\Contract\InputLimitException;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Contract\SourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Core\ResolvedSourceDiscovery;
use ItPack\DisenchantItCommand\Core\SourceDiscovery;
use ItPack\DisenchantItCommand\Factory\ResolvedSourceDiscoveryFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException as PhpRuntimeException;

#[CoversClass(ResolvedSourceDiscovery::class)]
final class ResolvedSourceDiscoveryEdgeCasesTest extends TestCase
{
    /** @return MockObject&SourceDiscoveryInterface */
    private function discovery(): MockObject
    {
        return $this->createMock(SourceDiscoveryInterface::class);
    }

    public function testPathNotStringThrowsPhpRuntimeException(): void
    {
        $wrapped = $this->discovery();
        $wrapped->expects($this->never())->method('discover');
        $resolved = new ResolvedSourceDiscovery($wrapped);

        $this->expectException(PhpRuntimeException::class);
        $this->expectExceptionMessage('Invalid discovery configuration.');
        $resolved->discover(
            ['values' => ['paths' => [123], 'exclude' => [], 'semconv' => []], 'origins' => []],
            '/root',
            '/root',
            '/root',
        );
    }

    public function testExclusionEmptyStringThrowsPhpRuntimeException(): void
    {
        $wrapped = $this->discovery();
        $wrapped->expects($this->never())->method('discover');
        $resolved = new ResolvedSourceDiscovery($wrapped);

        $this->expectException(PhpRuntimeException::class);
        $this->expectExceptionMessage('Invalid discovery configuration.');
        $resolved->discover(
            ['values' => ['paths' => ['/root/src/a.php'], 'exclude' => [''], 'semconv' => []], 'origins' => []],
            '/root',
            '/root',
            '/root',
        );
    }

    public function testSemconvNotArrayThrowsPhpRuntimeException(): void
    {
        $wrapped = $this->discovery();
        $wrapped->expects($this->never())->method('discover');
        $resolved = new ResolvedSourceDiscovery($wrapped);

        $this->expectException(PhpRuntimeException::class);
        $this->expectExceptionMessage('Invalid discovery configuration.');
        $resolved->discover(
            ['values' => ['paths' => ['/root/src/a.php'], 'exclude' => [], 'semconv' => 'not-array'], 'origins' => []],
            '/root',
            '/root',
            '/root',
        );
    }

    public function testSemconvPathNotStringThrowsPhpRuntimeException(): void
    {
        $wrapped = $this->discovery();
        $wrapped->expects($this->never())->method('discover');
        $resolved = new ResolvedSourceDiscovery($wrapped);

        $this->expectException(PhpRuntimeException::class);
        $this->expectExceptionMessage('Invalid discovery configuration.');
        $resolved->discover(
            [
                'values' => [
                    'paths' => [
                        '/root/src/a.php',
                    ],
                    'exclude' => [],
                    'semconv' => [
                        'path' => 123,
                    ],
                ],
                'origins' => [],
            ],
            '/root',
            '/root',
            '/root',
        );
    }
}

#[CoversClass(SourceDiscovery::class)]
final class SourceDiscoveryEdgeCasesTest extends TestCase
{
    public function testEntryLimitExceededThrowsInputLimitException(): void
    {
        $entries = ['file1.php', 'file2.php', 'file3.php'];
        $filesystem = $this->filesystem($entries);
        $discovery = new SourceDiscovery($filesystem, maxEntries: 2);
        $this->expectException(InputLimitException::class);
        $discovery->discover($entries);
    }

    public function testExclusionPatternMatchingFailsThrowsPhpRuntimeException(): void
    {
        $reflection = new ReflectionClass(SourceDiscovery::class);
        $method = $reflection->getMethod('hasExcludedPrefix');

        $discovery = new SourceDiscovery($this->filesystem([]));
        $this->expectException(PhpRuntimeException::class);
        $this->expectExceptionMessage('Exclusion pattern matching failed.');
        set_error_handler(fn (): bool => true);
        try {
            $method->invoke($discovery, 'a/b', [], ['~(']);
        } finally {
            restore_error_handler();
        }
    }

    public function testChildPathInvalidEntryThrowsPhpRuntimeException(): void
    {
        $reflection = new ReflectionClass(SourceDiscovery::class);
        $method = $reflection->getMethod('childPath');

        $discovery = new SourceDiscovery($this->filesystem([]));
        $this->expectException(PhpRuntimeException::class);
        $this->expectExceptionMessage('Invalid directory entry.');
        $method->invoke($discovery, 'src', '');
    }

    public function testChildPathWithSlashThrowsPhpRuntimeException(): void
    {
        $reflection = new ReflectionClass(SourceDiscovery::class);
        $method = $reflection->getMethod('childPath');

        $discovery = new SourceDiscovery($this->filesystem([]));
        $this->expectException(PhpRuntimeException::class);
        $this->expectExceptionMessage('Invalid directory entry.');
        $method->invoke($discovery, 'src', 'a/b');
    }

    /**
     * @return MockObject&DiscoveryFilesystemInterface
     * @param array<int, string> $entries
     */
    private function filesystem(array $entries = []): MockObject
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $map = [['', ['type' => 'directory', 'size' => 0]]];
        foreach ($entries as $path) {
            $map[] = [$path, ['type' => 'file', 'size' => 5]];
        }
        $filesystem->method('inspect')->willReturnMap($map);
        $filesystem->method('children')->willReturn([]);
        $filesystem->method('registrySize')->willReturn(null);
        return $filesystem;
    }
}

#[CoversClass(ResolvedSourceDiscoveryFactory::class)]
final class ResolvedSourceDiscoveryFactoryEdgeCasesTest extends TestCase
{
    public function testInvalidRootComponentThrowsPhpRuntimeException(): void
    {
        $factory = new ResolvedSourceDiscoveryFactory(static function (): ResolvedSourceDiscoveryInterface {
            self::fail('Builder must not be called.');
        });
        $this->expectException(PhpRuntimeException::class);
        $this->expectExceptionMessage('Invalid discovery root.');
        $factory->build('/a/./b');
    }

    public function testSymlinkInRootThrowsPhpRuntimeException(): void
    {
        $root = sys_get_temp_dir() . '/factory-symlink-' . bin2hex(random_bytes(8));
        mkdir($root);
        $link = $root . '-link';
        symlink($root, $link);
        try {
            $factory = new ResolvedSourceDiscoveryFactory(static function (): ResolvedSourceDiscoveryInterface {
                self::fail('Builder must not be called.');
            });
            $this->expectException(PhpRuntimeException::class);
            $this->expectExceptionMessage('Symlink in discovery root.');
            $factory->build($link);
        } finally {
            unlink($link);
            rmdir($root);
        }
    }

    public function testNonCanonicalRootThrowsPhpRuntimeException(): void
    {
        $root = sys_get_temp_dir() . '/factory-noncanonical-' . bin2hex(random_bytes(8));
        $parent = $root . '-parent';
        mkdir($parent);
        try {
            $factory = new ResolvedSourceDiscoveryFactory(static function (): ResolvedSourceDiscoveryInterface {
                self::fail('Builder must not be called.');
            });
            $this->expectException(PhpRuntimeException::class);
            $this->expectExceptionMessage('Invalid discovery root.');
            $factory->build($parent . '/sub/..');
        } finally {
            rmdir($parent);
        }
    }
}
