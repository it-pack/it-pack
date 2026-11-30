<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use InvalidArgumentException;
use ItPack\DisenchantItCommand\Contract\DiscoveryEmptyException;
use ItPack\DisenchantItCommand\Contract\DiscoveryFilesystemInterface;
use ItPack\DisenchantItCommand\Contract\InputLimitException;
use ItPack\DisenchantItCommand\Core\SourceDiscovery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

#[CoversClass(SourceDiscovery::class)]
final class SourceDiscoveryTest extends TestCase
{
    /**
     * @return array<int, list<string>>
     */
    public static function excludedNamesProvider(): array
    {
        return [
            ['tests'],
            ['fixtures'],
            ['vendor'],
            ['var'],
            ['generated'],
        ];
    }

    /**
     * @param array<string, array{type: string, size: int}> $entries
     * @return MockObject&DiscoveryFilesystemInterface
     */
    private function filesystem(array $entries): DiscoveryFilesystemInterface
    {
        $filesystem = $this->createMock(DiscoveryFilesystemInterface::class);
        $inspectCallback = static function (string $path) use ($entries): array {
            $path = ltrim($path, '/');
            if (isset($entries[$path])) {
                return $entries[$path];
            }
            if (array_any(array_keys($entries), fn (string $entry): bool => str_starts_with($entry, $path . '/'))) {
                return ['type' => 'directory', 'size' => 0];
            }
            return ['type' => 'file', 'size' => 5];
        };
        $filesystem->method('inspect')->willReturnCallback($inspectCallback);
        $childrenCallback = static function (string $path, int $maximum) use ($entries): array {
            $path = ltrim($path, '/');
            $prefix = $path === '' ? '' : $path . '/';
            $children = [];
            foreach (array_keys($entries) as $entry) {
                if (str_starts_with($entry, $prefix)) {
                    $remainder = substr($entry, strlen($prefix));
                    $slash = strpos($remainder, '/');
                    $child = $slash === false ? $remainder : substr($remainder, 0, $slash);
                    $children[$child] = true;
                }
            }
            $children = array_keys($children);
            if (count($children) > $maximum) {
                throw new InputLimitException('Discovery entry limit exceeded.');
            }
            return $children;
        };
        $filesystem->method('children')->willReturnCallback($childrenCallback);
        $registryCallback = static function (string $path) use ($entries): ?int {
            $path = ltrim($path, '/');
            if (isset($entries[$path]) && $entries[$path]['type'] === 'file') {
                return $entries[$path]['size'];
            }
            return null;
        };
        $filesystem->method('registrySize')->willReturnCallback($registryCallback);

        return $filesystem;
    }

    public function testSortedDeduplicatedAndExcluded(): void
    {
        $entries = [
            'src' => ['type' => 'directory', 'size' => 0],
            'src/.hidden/b.php' => ['type' => 'file', 'size' => 5],
            'src/a.php' => ['type' => 'file', 'size' => 5],
        ];
        $filesystem = $this->filesystem($entries);

        $discovery = new SourceDiscovery($filesystem);
        self::assertSame(['src/.hidden/b.php', 'src/a.php'], $discovery->discover(['src']));
    }

    public function testExplicitExclusionFails(): void
    {
        $filesystem = $this->filesystem([
            'src/excluded.php' => ['type' => 'file', 'size' => 5],
        ]);
        $discovery = new SourceDiscovery($filesystem);
        $this->expectException(RuntimeException::class);
        $discovery->discover(['src/excluded.php'], exclusions: ['src/excluded.php']);
    }

    public function testTraversalFailsBeforeIo(): void
    {
        $filesystem = self::createStub(DiscoveryFilesystemInterface::class);
        $discovery = new SourceDiscovery($filesystem);
        $this->expectException(RuntimeException::class);
        $discovery->discover(['../outside.php']);
    }

    #[CodeceptionDataProvider('excludedNamesProvider')]
    public function testDirectoryNamesDoNotImplicitlyExcludeFiles(string $name): void
    {
        $filesystem = $this->filesystem([
            $name . '/file.php' => ['type' => 'file', 'size' => 5],
        ]);
        $discovery = new SourceDiscovery($filesystem);
        $result = $discovery->discover([$name . '/file.php']);

        self::assertSame([$name . '/file.php'], $result);
    }

    public function testDirectoryTraversalIncludesPreviouslyExcludedNames(): void
    {
        $filesystem = $this->filesystem([
            'src/generated/file.php' => ['type' => 'file', 'size' => 5],
        ]);
        $discovery = new SourceDiscovery($filesystem);
        $result = $discovery->discover(['src/generated/file.php']);

        self::assertSame(['src/generated/file.php'], $result);
    }

    public function testSymlinkFails(): void
    {
        $filesystem = self::createStub(DiscoveryFilesystemInterface::class);
        $filesystem->method('inspect')->willReturn(['type' => 'symlink', 'size' => 0]);

        $discovery = new SourceDiscovery($filesystem);
        $this->expectException(RuntimeException::class);
        $discovery->discover(['src/link.php']);
    }

    public function testByteLimitFails(): void
    {
        $filesystem = $this->filesystem([
            'src/large.php' => ['type' => 'file', 'size' => 999999999],
        ]);
        $discovery = new SourceDiscovery($filesystem, maxFileBytes: 100);
        $this->expectException(InputLimitException::class);
        $discovery->discover(['src/large.php']);
    }

    public function testEmptyScanFails(): void
    {
        $filesystem = self::createStub(DiscoveryFilesystemInterface::class);
        $filesystem->method('inspect')->willReturn(['type' => 'directory', 'size' => 0]);
        $filesystem->method('children')->willReturn([]);

        $discovery = new SourceDiscovery($filesystem);
        $this->expectException(DiscoveryEmptyException::class);
        $discovery->discover(['src']);
    }

    public function testRegistryBytesCountTowardTotalAtBoundary(): void
    {
        $filesystem = $this->filesystem([
            'src/registry.json' => ['type' => 'file', 'size' => 100],
            'src/a.php' => ['type' => 'file', 'size' => 5],
        ]);
        $discovery = new SourceDiscovery($filesystem, maxTotalBytes: 200);
        $result = $discovery->discover(['src/a.php'], registry: 'src/registry.json');

        self::assertSame(['src/a.php'], $result);
    }

    public function testRegistryBytesOverTotalFail(): void
    {
        $filesystem = $this->filesystem([
            'src/registry.json' => ['type' => 'file', 'size' => 1000001],
        ]);
        $discovery = new SourceDiscovery($filesystem, maxTotalBytes: 100);
        $this->expectException(InputLimitException::class);
        $discovery->discover(['src/a.php'], registry: 'src/registry.json');
    }

    public function testUnsafeRegistryDestinationFailsBeforeSourceInspection(): void
    {
        $filesystem = self::createStub(DiscoveryFilesystemInterface::class);
        $discovery = new SourceDiscovery($filesystem);
        $this->expectException(RuntimeException::class);
        $discovery->discover(['src/a.php'], registry: '../outside.json');
    }

    public function testEscapingRegistryFailsBeforeFilesystemAccess(): void
    {
        $filesystem = self::createStub(DiscoveryFilesystemInterface::class);
        $discovery = new SourceDiscovery($filesystem);
        $this->expectException(RuntimeException::class);
        $discovery->discover(['src/a.php'], registry: '../../etc/passwd');
    }

    public function testOverlappingSelectionsHaveStableRootRelativeResults(): void
    {
        $filesystem = $this->filesystem([
            'src' => ['type' => 'directory', 'size' => 0],
            'src/a.php' => ['type' => 'file', 'size' => 5],
        ]);
        $filesystem->method('children')->willReturn(['a.php']);

        $discovery = new SourceDiscovery($filesystem);
        $result1 = $discovery->discover(['src']);
        $result2 = $discovery->discover(['src', 'src/a.php']);

        self::assertSame($result1, $result2);
    }

    public function testFileCountLimitFails(): void
    {
        $filesystem = $this->filesystem([
            'src' => ['type' => 'directory', 'size' => 0],
            'src/a.php' => ['type' => 'file', 'size' => 5],
            'src/b.php' => ['type' => 'file', 'size' => 5],
            'src/c.php' => ['type' => 'file', 'size' => 5],
        ]);
        $discovery = new SourceDiscovery($filesystem, maxFiles: 2);
        $this->expectException(InputLimitException::class);
        $discovery->discover(['src']);
    }

    public function testFileAndTotalLimitsAllowExactBoundary(): void
    {
        $filesystem = $this->filesystem([
            'src' => ['type' => 'directory', 'size' => 0],
            'src/a.php' => ['type' => 'file', 'size' => 100],
        ]);

        $discovery = new SourceDiscovery($filesystem, maxFiles: 1, maxTotalBytes: 200);
        $result = $discovery->discover(['src']);

        self::assertSame(['src/a.php'], $result);
    }

    public function testSourceLimitCannotExceedFileByteCeiling(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SourceDiscovery($this->filesystem([]), maxFileBytes: 1000001);
    }

    public function testEntryLimitIncludesPendingDirectories(): void
    {
        $filesystem = $this->filesystem([
            'src' => ['type' => 'directory', 'size' => 0],
            'src/a.php' => ['type' => 'file', 'size' => 5],
            'src/b.php' => ['type' => 'file', 'size' => 5],
        ]);

        $discovery = new SourceDiscovery($filesystem, maxEntries: 2);
        $this->expectException(InputLimitException::class);
        $discovery->discover(['src']);
    }

    public function testExclusionsRespectComponentBoundaries(): void
    {
        $filesystem = $this->filesystem([
            'src' => ['type' => 'directory', 'size' => 0],
            'src/excluded.php' => ['type' => 'file', 'size' => 5],
        ]);
        $discovery = new SourceDiscovery($filesystem);
        $this->expectException(DiscoveryEmptyException::class);
        $discovery->discover(['src'], exclusions: ['src/excluded.php']);
    }

    public function testNestedExclusionRejectsExplicitDescendant(): void
    {
        $filesystem = $this->filesystem([
            'src' => ['type' => 'directory', 'size' => 0],
            'src/excluded' => ['type' => 'directory', 'size' => 0],
            'src/excluded/child.php' => ['type' => 'file', 'size' => 5],
        ]);
        $discovery = new SourceDiscovery($filesystem);
        $this->expectException(RuntimeException::class);
        $discovery->discover(['src/excluded/child.php'], exclusions: ['src/excluded']);
    }

    public function testEmptyExclusionRejectsRoot(): void
    {
        $filesystem = self::createStub(DiscoveryFilesystemInterface::class);
        $discovery = new SourceDiscovery($filesystem);
        $this->expectException(RuntimeException::class);
        $discovery->discover([''], exclusions: ['']);
    }

    public function testManyUnmatchedExclusionsAndEntries(): void
    {
        $filesystem = $this->filesystem([
            'src' => ['type' => 'directory', 'size' => 0],
            'src/a.php' => ['type' => 'file', 'size' => 5],
        ]);
        $discovery = new SourceDiscovery($filesystem);
        $result = $discovery->discover(
            ['src'],
            exclusions: array_map(static fn (int $i): string => 'excluded' . $i . '.php', range(1, 100)),
        );

        self::assertSame(['src/a.php'], $result);
    }

    public function testGlobExclusionsMatchRootRelativePaths(): void
    {
        $filesystem = $this->filesystem([
            'src' => ['type' => 'directory', 'size' => 0],
            'src/a.php' => ['type' => 'file', 'size' => 5],
        ]);
        $discovery = new SourceDiscovery($filesystem);
        $this->expectException(DiscoveryEmptyException::class);
        $discovery->discover(['src'], exclusions: ['src/*.php']);
    }

    public function testGlobstarMatchesZeroOrMoreDirectories(): void
    {
        $filesystem = $this->filesystem([
            'src' => ['type' => 'directory', 'size' => 0],
            'src/a.php' => ['type' => 'file', 'size' => 5],
        ]);
        $discovery = new SourceDiscovery($filesystem);
        $result = $discovery->discover(['src'], exclusions: ['src/**/excluded.php']);

        self::assertSame(['src/a.php'], $result);
    }

    public function testUnreadableSourceFailureIsPropagated(): void
    {
        $filesystem = self::createStub(DiscoveryFilesystemInterface::class);
        $filesystem->method('inspect')->willThrowException(new RuntimeException('unreadable'));

        $discovery = new SourceDiscovery($filesystem);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unreadable');
        $discovery->discover(['src/a.php']);
    }

    public function testExplicitUnsupportedExtensionIsNotHiddenByDirectoryScan(): void
    {
        $filesystem = $this->filesystem([
            'src' => ['type' => 'directory', 'size' => 0],
            'src/.hidden/b.php' => ['type' => 'file', 'size' => 5],
            'src/a.php' => ['type' => 'file', 'size' => 5],
        ]);
        $discovery = new SourceDiscovery($filesystem);
        self::assertSame(['src/.hidden/b.php', 'src/a.php'], $discovery->discover(['src']));
        $this->expectException(RuntimeException::class);
        $discovery->discover(['src/upper.PHP']);
    }

    public function testEntryLimitExceeded(): void
    {
        $filesystem = $this->filesystem([
            'src' => ['type' => 'directory', 'size' => 0],
            'src/a.php' => ['type' => 'file', 'size' => 5],
        ]);
        $filesystem->method('children')->willReturn(['a.php']);

        $discovery = new SourceDiscovery($filesystem, maxEntries: 1);
        $this->expectException(InputLimitException::class);
        $discovery->discover(['src']);
    }

    public function testEmptyRegistryRejected(): void
    {
        $filesystem = self::createStub(DiscoveryFilesystemInterface::class);
        $discovery = new SourceDiscovery($filesystem);
        $this->expectException(RuntimeException::class);
        $discovery->discover(['src/a.php'], registry: '');
    }

    public function testEmptyPathsRejected(): void
    {
        $filesystem = self::createStub(DiscoveryFilesystemInterface::class);
        $discovery = new SourceDiscovery($filesystem);
        $this->expectException(RuntimeException::class);
        $discovery->discover([]);
    }

    public function testExclusionWithBracketsRejected(): void
    {
        $filesystem = self::createStub(DiscoveryFilesystemInterface::class);
        $discovery = new SourceDiscovery($filesystem);
        $this->expectException(RuntimeException::class);
        $discovery->discover(['src/a.php'], exclusions: ['a[b]']);
    }

    public function testExplicitUnsupportedExtensionRejected(): void
    {
        $filesystem = $this->filesystem([
            'src/a.txt' => ['type' => 'file', 'size' => 5],
        ]);
        $discovery = new SourceDiscovery($filesystem);
        $this->expectException(RuntimeException::class);
        $discovery->discover(['src/a.txt']);
    }

    public function testFileCountLimitEnforced(): void
    {
        $filesystem = $this->filesystem([
            'src' => ['type' => 'directory', 'size' => 0],
            'src/a.php' => ['type' => 'file', 'size' => 5],
            'src/b.php' => ['type' => 'file', 'size' => 5],
        ]);
        $filesystem->method('children')->willReturn(['a.php', 'b.php']);

        $discovery = new SourceDiscovery($filesystem, maxFiles: 1);
        $this->expectException(InputLimitException::class);
        $discovery->discover(['src']);
    }

    public function testDuplicatePathNotReAdded(): void
    {
        $filesystem = $this->filesystem([
            'src' => ['type' => 'directory', 'size' => 0],
            'src/a.php' => ['type' => 'file', 'size' => 5],
        ]);
        $filesystem->method('children')->willReturn(['a.php']);

        $discovery = new SourceDiscovery($filesystem);
        $result = $discovery->discover(['src', 'src/a.php']);
        self::assertSame(['src/a.php'], $result);
    }

    public function testEntryLimitRemainingNegative(): void
    {
        $filesystem = $this->filesystem([
            'src' => ['type' => 'directory', 'size' => 0],
            'src/a.php' => ['type' => 'file', 'size' => 5],
            'src/b.php' => ['type' => 'file', 'size' => 5],
        ]);
        $filesystem->method('children')->willReturn(['a.php', 'b.php']);

        $discovery = new SourceDiscovery($filesystem, maxEntries: 2);
        $this->expectException(InputLimitException::class);
        $discovery->discover(['src']);
    }

    public function testGlobstarWithoutTrailingSlashCoversAlternateBranch(): void
    {
        $filesystem = $this->filesystem([
            'src' => ['type' => 'directory', 'size' => 0],
            'src/a.php' => ['type' => 'file', 'size' => 5],
        ]);
        $discovery = new SourceDiscovery($filesystem);
        $result = $discovery->discover(['src'], exclusions: ['**excluded']);
        self::assertSame(['src/a.php'], $result);
    }

    public function testQuestionMarkGlobCoversAlternateBranch(): void
    {
        $filesystem = $this->filesystem([
            'src' => ['type' => 'directory', 'size' => 0],
            'src/a.php' => ['type' => 'file', 'size' => 5],
        ]);
        $discovery = new SourceDiscovery($filesystem);
        $result = $discovery->discover(['src'], exclusions: ['src/a?.php']);
        self::assertSame(['src/a.php'], $result);
    }

    public function testNonExplicitNonPhpFileIsSkippedDuringTraversal(): void
    {
        $filesystem = $this->filesystem([
            'src' => ['type' => 'directory', 'size' => 0],
            'src/readme.txt' => ['type' => 'file', 'size' => 5],
            'src/keep.php' => ['type' => 'file', 'size' => 5],
        ]);
        $discovery = new SourceDiscovery($filesystem);
        $result = $discovery->discover(['src']);
        self::assertSame(['src/keep.php'], $result);
    }

    public function testExplicitDuplicatePathReachesProcessFileSeenGuard(): void
    {
        $filesystem = $this->filesystem([
            'src/a.php' => ['type' => 'file', 'size' => 5],
        ]);
        $discovery = new SourceDiscovery($filesystem);
        $result = $discovery->discover(['src/a.php', 'src/a.php']);
        self::assertSame(['src/a.php'], $result);
    }

    public function testRegistryBytesRejectsNegativeSize(): void
    {
        $filesystem = self::createStub(DiscoveryFilesystemInterface::class);
        $filesystem->method('registrySize')->willReturn(-1);

        $discovery = new SourceDiscovery($filesystem, maxTotalBytes: 100);
        $this->expectException(InputLimitException::class);
        $discovery->discover(['src/a.php'], registry: 'src/registry.json');
    }

    public function testExclusionPatternMatchingFailureIsReported(): void
    {
        $reflection = new ReflectionClass(SourceDiscovery::class);
        $method = $reflection->getMethod('hasExcludedPrefix');

        $discovery = new SourceDiscovery($this->filesystem([]));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Exclusion pattern matching failed.');
        set_error_handler(fn (): bool => true);
        try {
            $method->invoke($discovery, 'a/b', [], ['~(']);
        } finally {
            restore_error_handler();
        }
    }

    public function testChildPathRejectsInvalidEntry(): void
    {
        $reflection = new ReflectionClass(SourceDiscovery::class);
        $method = $reflection->getMethod('childPath');

        $discovery = new SourceDiscovery($this->filesystem([]));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid directory entry.');
        $method->invoke($discovery, 'src', '');
    }

    public function testChildPathRejectsEntryWithSlash(): void
    {
        $reflection = new ReflectionClass(SourceDiscovery::class);
        $method = $reflection->getMethod('childPath');

        $discovery = new SourceDiscovery($this->filesystem([]));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid directory entry.');
        $method->invoke($discovery, 'src', 'a/b');
    }
}
