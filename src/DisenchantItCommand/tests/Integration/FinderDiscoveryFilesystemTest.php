<?php

declare(strict_types=1);

namespace Tests\Integration;

use ItPack\DisenchantItCommand\Adapter\FinderDiscoveryFilesystem;
use ItPack\DisenchantItCommand\Core\SourceDiscovery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(FinderDiscoveryFilesystem::class)]
final class FinderDiscoveryFilesystemTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/discovery-' . bin2hex(random_bytes(8));
        mkdir($this->root);
        mkdir($this->root . '/src');
        mkdir($this->root . '/src/.hidden');
        file_put_contents($this->root . '/src/a.php', '<?php');
        file_put_contents($this->root . '/src/.hidden/b.php', '<?php');
        file_put_contents($this->root . '/src/other.txt', 'text');
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if (!$entry instanceof \SplFileInfo) {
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
        $discovery = new SourceDiscovery(new FinderDiscoveryFilesystem($this->root));
        self::assertSame(['src/.hidden/b.php', 'src/a.php'], $discovery->discover(['src', 'src/a.php']));
        self::assertSame(['src/a.php'], $discovery->discover(['src'], ['src/.hidden']));
        self::assertSame(['src/.hidden/b.php'], $discovery->discover(['src'], registry: 'src/a.php'));
    }

    public function testDirectoryEntryLimitFails(): void
    {
        $filesystem = new FinderDiscoveryFilesystem($this->root);
        $this->expectException(RuntimeException::class);
        $filesystem->children('src', 2);
    }

    public function testSymlinkInTreeFailsEvenWhenNotFollowed(): void
    {
        symlink($this->root . '/src/a.php', $this->root . '/src/link.php');
        $this->expectException(RuntimeException::class);
        new SourceDiscovery(new FinderDiscoveryFilesystem($this->root))->discover(['src']);
    }

    public function testSymlinkParentIsRejected(): void
    {
        symlink($this->root . '/src', $this->root . '/link');
        $this->expectException(RuntimeException::class);
        new FinderDiscoveryFilesystem($this->root)->inspect('link/a.php');
    }

    public function testUnreadableSourceIsRejected(): void
    {
        $path = $this->root . '/src/a.php';
        chmod($path, 0o000);
        clearstatcache(true, $path);
        if (is_readable($path)) {
            chmod($path, 0o600);
            self::markTestSkipped('Current account can read mode-000 files.');
        }
        try {
            $this->expectException(RuntimeException::class);
            new FinderDiscoveryFilesystem($this->root)->inspect('src/a.php');
        } finally {
            chmod($path, 0o600);
        }
    }

    public function testRegistryChecksMissingAndSymlinkDestinations(): void
    {
        $filesystem = new FinderDiscoveryFilesystem($this->root);
        self::assertNull($filesystem->registrySize('src/new.php'));
        self::assertSame(5, $filesystem->registrySize('src/a.php'));
        symlink($this->root . '/src/a.php', $this->root . '/src/registry.php');
        $this->expectException(RuntimeException::class);
        $filesystem->registrySize('src/registry.php');
    }

    public function testTraversalAndMissingPathsAreRejected(): void
    {
        $filesystem = new FinderDiscoveryFilesystem($this->root);
        try {
            $filesystem->inspect('../outside.php');
            self::fail('Traversal must fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('Invalid discovery path.', $exception->getMessage());
        }
        $this->expectException(RuntimeException::class);
        $filesystem->inspect('src/missing.php');
    }
}
