<?php

declare(strict_types=1);

namespace Tests\Integration;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use InvalidArgumentException;
use ItPack\DisenchantItCommand\Adapter\FinderDiscoveryFilesystem;
use ItPack\DisenchantItCommand\Adapter\RootBoundSourceDiscovery;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Core\ResolvedSourceDiscovery;
use ItPack\DisenchantItCommand\Core\SourceDiscovery;
use ItPack\DisenchantItCommand\Factory\ProductionSourceDiscovery;
use ItPack\DisenchantItCommand\Factory\ResolvedSourceDiscoveryFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Finder\Finder;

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
        $discovery = $this->factory()->build($this->root);
        $configuration = ['values' => ['paths' => [$this->root], 'exclude' => [], 'semconv' => []], 'origins' => []];
        self::assertSame(['a.php'], $discovery->discover($configuration, $this->root, $this->root, $this->root));

        $this->expectException(RuntimeException::class);
        $discovery->discover($configuration, dirname($this->root), $this->root, $this->root);
    }

    /** @return iterable<string, array{string}> */
    public static function symlinkRoots(): iterable
    {
        yield 'root' => [''];
        yield 'ancestor' => ['/subdir'];
    }

    #[DataProvider('symlinkRoots')]
    #[CodeceptionDataProvider('symlinkRoots')]
    public function testRootSymlinkAndAncestorSymlinkAreRejected(string $suffix): void
    {
        $link = $this->root . '-link';
        symlink($this->root, $link);
        try {
            try {
                $this->factory()->build($link . $suffix);
                self::fail('Expected an unsafe root to be rejected.');
            } catch (RuntimeException $exception) {
                self::assertSame('Symlink in discovery root.', $exception->getMessage());
            }
        } finally {
            unlink($link);
        }
    }

    public function testLimitsArePassedToDiscovery(): void
    {
        $discovery = $this->factory()->build($this->root, maxFileBytes: 1);
        $configuration = ['values' => ['paths' => [$this->root], 'exclude' => [], 'semconv' => []], 'origins' => []];
        $this->expectException(RuntimeException::class);
        $discovery->discover($configuration, $this->root, $this->root, $this->root);
    }

    public function testProductionCompositionHonorsExactAndCustomByteLimits(): void
    {
        $configuration = [
            'values' => ['paths' => [$this->root . '/a.php'], 'exclude' => [], 'semconv' => []],
            'origins' => [],
        ];
        $factory = ProductionSourceDiscovery::factory();
        $discovery = $factory->build($this->root, maxFileBytes: 5, maxTotalBytes: 5);
        self::assertSame(['a.php'], $discovery->discover($configuration, $this->root, $this->root, $this->root));

        $this->expectException(RuntimeException::class);
        $factory->build($this->root, maxFileBytes: 4)->discover($configuration, $this->root, $this->root, $this->root);
    }

    public function testInvalidLimitsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->factory()->build($this->root, maxEntries: 0);
    }

    public function testBuilderReceivesValidatedRootAndLimits(): void
    {
        $expected = self::createStub(ResolvedSourceDiscoveryInterface::class);
        $arguments = null;
        $factory = new ResolvedSourceDiscoveryFactory(
            static function (
                string $root,
                int $files,
                int $bytes,
                int $total,
                int $entries,
            ) use (&$arguments, $expected): ResolvedSourceDiscoveryInterface {
                $arguments = [$root, $files, $bytes, $total, $entries];
                return $expected;
            },
        );
        self::assertSame($expected, $factory->build($this->root, 1, 2, 3, 4));
        self::assertSame([$this->root, 1, 2, 3, 4], $arguments);
    }

    public function testInvalidRootDoesNotReachBuilder(): void
    {
        $factory = new ResolvedSourceDiscoveryFactory(static function (): ResolvedSourceDiscoveryInterface {
            self::fail('The builder must not receive an invalid root.');
        });
        $this->expectExceptionMessage('Invalid discovery root.');
        $factory->build('relative');
    }

    private function factory(): ResolvedSourceDiscoveryFactory
    {
        return new ResolvedSourceDiscoveryFactory(
            static function (
                string $root,
                int $files,
                int $bytes,
                int $total,
                int $entries,
            ): ResolvedSourceDiscoveryInterface {
                $filesystem = new FinderDiscoveryFilesystem($root, static fn (): Finder => new Finder());
                return new RootBoundSourceDiscovery(
                    $root,
                    new ResolvedSourceDiscovery(new SourceDiscovery($filesystem, $files, $bytes, $total, $entries)),
                );
            },
        );
    }
}
