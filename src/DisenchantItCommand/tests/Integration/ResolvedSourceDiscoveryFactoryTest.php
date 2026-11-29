<?php

declare(strict_types=1);

namespace Tests\Integration;

use ItPack\DisenchantItCommand\Factory\ResolvedSourceDiscoveryFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ResolvedSourceDiscoveryFactory::class)]
final class ResolvedSourceDiscoveryFactoryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/discovery-factory-' . bin2hex(random_bytes(8));
        mkdir($this->root);
        mkdir($this->root . '/subdir');
        file_put_contents($this->root . '/a.php', '<?php');
    }

    protected function tearDown(): void
    {
        unlink($this->root . '/a.php');
        rmdir($this->root . '/subdir');
        rmdir($this->root);
    }

    public function testDiscoveryUsesPinnedRoot(): void
    {
        $discovery = new ResolvedSourceDiscoveryFactory()->build($this->root);
        $configuration = ['values' => ['paths' => [$this->root], 'exclude' => [], 'semconv' => []], 'origins' => []];
        self::assertSame(['a.php'], $discovery->discover($configuration, $this->root, $this->root, $this->root));

        $this->expectException(RuntimeException::class);
        $discovery->discover($configuration, dirname($this->root), $this->root, $this->root);
    }

    public function testRootSymlinkAndAncestorSymlinkAreRejected(): void
    {
        $link = $this->root . '-link';
        symlink($this->root, $link);
        try {
            foreach ([$link, $link . '/subdir'] as $path) {
                try {
                    new ResolvedSourceDiscoveryFactory()->build($path);
                    self::fail('Expected an unsafe root to be rejected.');
                } catch (RuntimeException $exception) {
                    self::assertSame('Symlink in discovery root.', $exception->getMessage());
                }
            }
        } finally {
            unlink($link);
        }
    }

    public function testLimitsArePassedToDiscovery(): void
    {
        $discovery = new ResolvedSourceDiscoveryFactory()->build($this->root, maxFileBytes: 1);
        $configuration = ['values' => ['paths' => [$this->root], 'exclude' => [], 'semconv' => []], 'origins' => []];
        $this->expectException(RuntimeException::class);
        $discovery->discover($configuration, $this->root, $this->root, $this->root);
    }

    public function testInvalidLimitsAreRejected(): void
    {
        $this->expectException(RuntimeException::class);
        new ResolvedSourceDiscoveryFactory()->build($this->root, maxEntries: 0);
    }
}
