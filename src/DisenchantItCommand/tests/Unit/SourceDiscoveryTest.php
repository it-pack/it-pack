<?php

declare(strict_types=1);

namespace Tests\Unit;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use ItPack\DisenchantItCommand\Contract\DiscoveryEmptyException;
use ItPack\DisenchantItCommand\Contract\DiscoveryFilesystemInterface;
use ItPack\DisenchantItCommand\Contract\InputLimitException;
use ItPack\DisenchantItCommand\Core\SourceDiscovery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use InvalidArgumentException;
use RuntimeException;

#[CoversClass(SourceDiscovery::class)]
final class SourceDiscoveryTest extends TestCase
{
    public function testSortedDeduplicatedAndExcluded(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->method('inspect')->willReturnCallback(static fn (string $path): array => [
            'type' => $path === 'src' ? 'directory' : 'file', 'size' => 5,
        ]);
        $filesystem->method('children')->willReturn(['z.php', 'a.php', 'vendor', 'registry.php']);
        self::assertSame(['src/a.php', 'src/z.php'], new SourceDiscovery($filesystem)
            ->discover(['src', 'src/a.php'], ['src/vendor'], 'src/registry.php'));
    }

    public function testExplicitExclusionFails(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->expects($this->never())->method('inspect');
        $this->expectException(RuntimeException::class);
        new SourceDiscovery($filesystem)->discover(['src/vendor/a.php'], ['src/vendor']);
    }

    public function testTraversalFailsBeforeIo(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->expects($this->never())->method('inspect');
        $this->expectException(RuntimeException::class);
        new SourceDiscovery($filesystem)->discover(['../a.php']);
    }

    #[DataProvider('directoryPaths')]
    #[CodeceptionDataProvider('directoryPaths')]
    public function testDirectoryNamesDoNotImplicitlyExcludeFiles(string $path): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->method('inspect')->willReturn(['type' => 'file', 'size' => 1]);
        self::assertSame([$path], new SourceDiscovery($filesystem)->discover([$path]));
    }

    /** @return iterable<string, array{string}> */
    public static function directoryPaths(): iterable
    {
        yield 'tests' => ['tests/Example.php'];
        yield 'fixtures' => ['fixtures/Example.php'];
        yield 'vendor' => ['vendor/Example.php'];
        yield 'var' => ['src/var/Example.php'];
        yield 'generated' => ['src/generated/Example.php'];
    }

    public function testDirectoryTraversalIncludesPreviouslyExcludedNames(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->method('inspect')->willReturnCallback(static fn (string $path): array => [
            'type' => str_ends_with($path, '.php') ? 'file' : 'directory', 'size' => 1,
        ]);
        $filesystem->method('children')->willReturnCallback(static fn (string $path): array => match ($path) {
            '' => ['tests', 'fixtures', 'vendor', 'var', 'generated'],
            default => ['Example.php'],
        });
        self::assertSame(
            [
                'fixtures/Example.php', 'generated/Example.php', 'tests/Example.php', 'var/Example.php',
                'vendor/Example.php',
            ],
            new SourceDiscovery($filesystem)->discover(['']),
        );
    }

    public function testSymlinkFails(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->method('inspect')->willReturn(['type' => 'symlink', 'size' => 0]);
        $this->expectException(RuntimeException::class);
        new SourceDiscovery($filesystem)->discover(['src']);
    }

    public function testByteLimitFails(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->method('inspect')->willReturn(['type' => 'file', 'size' => 6]);
        $this->expectException(InputLimitException::class);
        new SourceDiscovery($filesystem, maxFileBytes: 5)->discover(['a.php']);
    }

    public function testEmptyScanFails(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->method('inspect')->willReturn(['type' => 'directory', 'size' => 0]);
        $filesystem->method('children')->willReturn([]);
        $this->expectException(DiscoveryEmptyException::class);
        new SourceDiscovery($filesystem)->discover(['src']);
    }

    public function testRegistryBytesCountTowardTotalAtBoundary(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->expects($this->once())
            ->method('registrySize')
            ->with('registry.php')
            ->willReturn(4);
        $filesystem->method('inspect')->willReturn(['type' => 'file', 'size' => 6]);
        self::assertSame(['src/a.php'], new SourceDiscovery($filesystem, maxTotalBytes: 10)
            ->discover(['src/a.php'], registry: 'registry.php'));
    }

    public function testRegistryBytesOverTotalFail(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->method('registrySize')->willReturn(5);
        $filesystem->method('inspect')->willReturn(['type' => 'file', 'size' => 6]);
        $this->expectException(RuntimeException::class);
        new SourceDiscovery($filesystem, maxTotalBytes: 10)->discover(['src/a.php'], registry: 'registry.php');
    }

    public function testUnsafeRegistryDestinationFailsBeforeSourceInspection(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->method('registrySize')
            ->willThrowException(new RuntimeException('Unsafe destination.'));
        $filesystem->expects($this->never())->method('inspect');
        $this->expectException(RuntimeException::class);
        new SourceDiscovery($filesystem)->discover(['src/a.php'], registry: 'registry.php');
    }

    public function testExplicitRegistryIsRejected(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->method('registrySize')->willReturn(null);
        $filesystem->expects($this->never())->method('inspect');
        $this->expectException(RuntimeException::class);
        new SourceDiscovery($filesystem)->discover(['registry.php'], registry: 'registry.php');
    }

    public function testEscapingRegistryFailsBeforeFilesystemAccess(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->expects($this->never())->method('registrySize');
        $this->expectException(RuntimeException::class);
        new SourceDiscovery($filesystem)->discover(['src'], registry: '../registry.php');
    }

    public function testOverlappingSelectionsHaveStableRootRelativeResults(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->method('inspect')->willReturnCallback(static fn (string $path): array => [
            'type' => in_array($path, ['src', 'src/nested'], true) ? 'directory' : 'file', 'size' => 1,
        ]);
        $filesystem->method('children')
            ->willReturnCallback(static fn (string $path): array => match ($path) {
                'src' => ['nested', 'a.php'],
                'src/nested' => ['b.php'],
                default => throw new RuntimeException('Unexpected directory.'),
            });
        $discovery = new SourceDiscovery($filesystem);
        self::assertSame(
            ['src/a.php', 'src/nested/b.php'],
            $discovery->discover(['src/nested', 'src', 'src/nested/b.php']),
        );
        self::assertSame(
            ['src/a.php', 'src/nested/b.php'],
            $discovery->discover(['src', 'src/nested/b.php', 'src/nested']),
        );
    }

    public function testFileCountLimitFails(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->method('inspect')->willReturn(['type' => 'file', 'size' => 1]);
        $this->expectException(InputLimitException::class);
        new SourceDiscovery($filesystem, maxFiles: 1)->discover(['a.php', 'b.php']);
    }

    public function testFileAndTotalLimitsAllowExactBoundary(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->method('inspect')->willReturn(['type' => 'file', 'size' => 5]);
        self::assertSame(
            ['a.php', 'b.php'],
            new SourceDiscovery($filesystem, maxFiles: 2, maxFileBytes: 5, maxTotalBytes: 10)
                ->discover(['b.php', 'a.php']),
        );
    }

    public function testSourceLimitCannotExceedSdkCeiling(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $this->expectException(InvalidArgumentException::class);
        new SourceDiscovery($filesystem, maxFileBytes: 1000001);
    }

    public function testExclusionsRespectComponentBoundaries(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->method('inspect')->willReturn(['type' => 'file', 'size' => 1]);
        self::assertSame(
            ['src/vendorized.php'],
            new SourceDiscovery($filesystem)->discover(['src/vendorized.php'], ['src/vendor']),
        );
    }

    public function testNestedExclusionRejectsExplicitDescendant(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->expects($this->never())->method('inspect');
        $this->expectExceptionMessage('Explicit path is excluded.');
        new SourceDiscovery($filesystem)->discover(['src/private/nested/file.php'], ['src/private']);
    }

    public function testEmptyExclusionRejectsRoot(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->expects($this->never())->method('inspect');
        $this->expectExceptionMessage('Explicit path is excluded.');
        new SourceDiscovery($filesystem)->discover([''], ['']);
    }

    public function testManyUnmatchedExclusionsAndEntries(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->method('inspect')->willReturnCallback(static fn (string $path): array => [
            'type' => $path === 'src' ? 'directory' : 'file', 'size' => 1,
        ]);
        $children = array_map(static fn (int $i): string => 'file' . $i . '.php', range(1, 1000));
        $filesystem->method('children')->willReturn($children);
        $exclusions = array_map(static fn (int $i): string => 'excluded' . $i, range(1, 1000));
        self::assertCount(1000, new SourceDiscovery($filesystem)->discover(['src'], $exclusions));
    }

    public function testGlobExclusionsMatchRootRelativePaths(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->method('inspect')->willReturnCallback(static fn (string $path): array => [
            'type' => $path === 'src' ? 'directory' : 'file', 'size' => 1,
        ]);
        $filesystem->method('children')->willReturn(['a.php', 'b.php', 'keep.php']);
        self::assertSame(['src/keep.php'], new SourceDiscovery($filesystem)->discover(['src'], ['src/?.php']));
        $this->expectExceptionMessage('Explicit path is excluded.');
        new SourceDiscovery($filesystem)->discover(['vendor/nested/a.php'], ['vendor/**']);
    }

    public function testGlobstarMatchesZeroOrMoreDirectories(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->expects($this->never())->method('inspect');
        $this->expectExceptionMessage('Explicit path is excluded.');
        new SourceDiscovery($filesystem)->discover(['src/nested/cache/a.php'], ['src/**/cache']);
    }

    public function testUnreadableSourceFailureIsPropagated(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->method('inspect')
            ->willThrowException(new RuntimeException('Unreadable source.'));
        $this->expectExceptionMessage('Unreadable source.');
        new SourceDiscovery($filesystem)->discover(['src/a.php']);
    }

    public function testEntryLimitIncludesPendingDirectories(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->method('inspect')->willReturn(['type' => 'directory', 'size' => 0]);
        $filesystem->expects($this->once())->method('children')
            ->with('src', 1)
            ->willReturn(['a.php', 'b.php']);
        $this->expectException(InputLimitException::class);
        new SourceDiscovery($filesystem, maxEntries: 2)->discover(['src']);
    }

    public function testExplicitUnsupportedExtensionIsNotHiddenByDirectoryScan(): void
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $filesystem->method('inspect')->willReturnCallback(static fn (string $path): array => [
            'type' => $path === 'src' ? 'directory' : 'file', 'size' => 1,
        ]);
        $filesystem->method('children')->willReturn(['a.txt', 'b.php']);
        $this->expectException(RuntimeException::class);
        new SourceDiscovery($filesystem)->discover(['src', 'src/a.txt']);
    }
}
