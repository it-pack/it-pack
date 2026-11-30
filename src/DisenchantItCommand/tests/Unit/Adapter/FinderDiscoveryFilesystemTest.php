<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use FilesystemIterator;
use ItPack\DisenchantItCommand\Adapter\FinderDiscoveryFilesystem;
use ItPack\DisenchantItCommand\Contract\InputLimitException;
use ItPack\DisenchantItCommand\Core\SourceDiscovery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Finder\Finder;

#[CoversClass(FinderDiscoveryFilesystem::class)]
final class FinderDiscoveryFilesystemTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/finder-unit-' . bin2hex(random_bytes(8));
        mkdir($this->root);
        mkdir($this->root . '/src');
        mkdir($this->root . '/src/.hidden');
        file_put_contents($this->root . '/src/a.php', '<?php');
        file_put_contents($this->root . '/src/.hidden/b.php', '<?php');
        file_put_contents($this->root . '/src/other.txt', 'text');
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if (!$entry instanceof SplFileInfo) {
                throw new RuntimeException('Invalid temporary directory entry.');
            }
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($this->root);
    }

    public function testDiscoveryIncludesHiddenFilesAndDeduplicates(): void
    {
        $discovery = new SourceDiscovery(
            new FinderDiscoveryFilesystem($this->root, static fn (): Finder => new Finder()),
        );
        self::assertSame(['src/.hidden/b.php', 'src/a.php'], $discovery->discover(['src', 'src/a.php']));
        self::assertSame(['src/a.php'], $discovery->discover(['src'], ['src/.hidden']));
    }

    public function testDirectoryEntryLimitFails(): void
    {
        $filesystem = new FinderDiscoveryFilesystem($this->root, static fn (): Finder => new Finder());
        $this->expectException(InputLimitException::class);
        $filesystem->children('src', 2);
    }

    public function testCreatesFreshFinderForEachEnumeration(): void
    {
        $calls = 0;
        $filesystem = new FinderDiscoveryFilesystem($this->root, static function () use (&$calls): Finder {
            ++$calls;
            return new Finder();
        });

        self::assertCount(3, $filesystem->children('src', 3));
        self::assertSame(['b.php'], $filesystem->children('src/.hidden', 1));
        self::assertSame(2, $calls);
    }

    public function testSymlinkInTreeFailsEvenWhenNotFollowed(): void
    {
        symlink($this->root . '/src/a.php', $this->root . '/src/link.php');
        $this->expectException(RuntimeException::class);
        new SourceDiscovery(
            new FinderDiscoveryFilesystem($this->root, static fn (): Finder => new Finder()),
        )->discover(['src']);
    }

    public function testSymlinkParentIsRejected(): void
    {
        symlink($this->root . '/src', $this->root . '/link');
        $this->expectException(RuntimeException::class);
        new FinderDiscoveryFilesystem($this->root, static fn (): Finder => new Finder())->inspect('link/a.php');
    }

    public function testRootThroughSymlinkAncestorIsRejected(): void
    {
        symlink($this->root . '/src', $this->root . '/link');
        $this->expectExceptionMessage('Invalid discovery root.');
        new FinderDiscoveryFilesystem($this->root . '/link/.hidden', static fn (): Finder => new Finder());
    }

    public function testRootMustBeCanonical(): void
    {
        $this->expectExceptionMessage('Invalid discovery root.');
        new FinderDiscoveryFilesystem($this->root . '/src/..', static fn (): Finder => new Finder());
    }

    public function testReplacedRootIsRejected(): void
    {
        $filesystem = new FinderDiscoveryFilesystem($this->root, static fn (): Finder => new Finder());
        $original = $this->root . '-original';
        rename($this->root, $original);
        mkdir($this->root);
        try {
            $this->expectExceptionMessage('Unsafe discovery root.');
            $filesystem->inspect('');
        } finally {
            rmdir($this->root);
            rename($original, $this->root);
        }
    }

    public function testRootAncestorReplacedBySymlinkIsRejected(): void
    {
        mkdir($this->root . '/parent');
        mkdir($this->root . '/parent/root');
        file_put_contents($this->root . '/parent/root/example.php', '<?php');
        $filesystem = new FinderDiscoveryFilesystem($this->root . '/parent/root', static fn (): Finder => new Finder());
        rename($this->root . '/parent', $this->root . '/moved');
        symlink($this->root . '/moved', $this->root . '/parent');

        try {
            $this->expectExceptionMessage('Unsafe discovery root.');
            $filesystem->inspect('example.php');
        } finally {
            unlink($this->root . '/parent');
            rename($this->root . '/moved', $this->root . '/parent');
        }
    }

    public function testRegistryChecksMissingAndSymlinkDestinations(): void
    {
        $filesystem = new FinderDiscoveryFilesystem($this->root, static fn (): Finder => new Finder());
        self::assertNull($filesystem->registrySize('src/new.php'));
        self::assertSame(5, $filesystem->registrySize('src/a.php'));
        symlink($this->root . '/src/a.php', $this->root . '/src/registry.php');
        $this->expectException(RuntimeException::class);
        $filesystem->registrySize('src/registry.php');
    }

    public function testTraversalAndMissingPathsAreRejected(): void
    {
        $filesystem = new FinderDiscoveryFilesystem($this->root, static fn (): Finder => new Finder());
        try {
            $filesystem->inspect('../outside.php');
            self::fail('Traversal must fail.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('Invalid discovery path.', $runtimeException->getMessage());
        }
        $this->expectException(RuntimeException::class);
        $filesystem->inspect('src/missing.php');
    }

    public function testInspectReturnsSymlinkType(): void
    {
        symlink($this->root . '/src/a.php', $this->root . '/src/link.php');
        $filesystem = new FinderDiscoveryFilesystem($this->root, static fn (): Finder => new Finder());
        $entry = $filesystem->inspect('src/link.php');
        self::assertSame('symlink', $entry['type']);
        self::assertSame(0, $entry['size']);
    }

    public function testInspectReturnsDirectoryType(): void
    {
        $filesystem = new FinderDiscoveryFilesystem($this->root, static fn (): Finder => new Finder());
        $entry = $filesystem->inspect('src');
        self::assertSame('directory', $entry['type']);
        self::assertSame(0, $entry['size']);
    }

    public function testInspectReturnsFileType(): void
    {
        $filesystem = new FinderDiscoveryFilesystem($this->root, static fn (): Finder => new Finder());
        $entry = $filesystem->inspect('src/a.php');
        self::assertSame('file', $entry['type']);
        self::assertSame(5, $entry['size']);
    }

    public function testChildrenListsDirectoryEntries(): void
    {
        $filesystem = new FinderDiscoveryFilesystem($this->root, static fn (): Finder => new Finder());
        $children = $filesystem->children('src', 10);
        self::assertContains('.hidden', $children);
        self::assertContains('a.php', $children);
        self::assertContains('other.txt', $children);
    }
}
