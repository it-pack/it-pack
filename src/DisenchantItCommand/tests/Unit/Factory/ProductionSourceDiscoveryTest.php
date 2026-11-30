<?php

declare(strict_types=1);

namespace Tests\Unit\Factory;

use ItPack\DisenchantItCommand\Factory\ProductionSourceDiscovery;
use ItPack\DisenchantItCommand\Factory\ResolvedSourceDiscoveryFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ProductionSourceDiscovery::class)]
final class ProductionSourceDiscoveryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/production-discovery-' . bin2hex(random_bytes(8));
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

    public function testFactoryReturnsWorkingDiscovery(): void
    {
        $factory = ProductionSourceDiscovery::factory();
        self::assertInstanceOf(ResolvedSourceDiscoveryFactory::class, $factory);

        $discovery = $factory->build($this->root);
        $configuration = ['values' => ['paths' => [$this->root], 'exclude' => [], 'semconv' => []], 'origins' => []];
        self::assertSame(['a.php'], $discovery->discover($configuration, $this->root, $this->root, $this->root));
    }

    public function testFactoryRespectsByteLimits(): void
    {
        $factory = ProductionSourceDiscovery::factory();
        $configuration = [
            'values' => [
                'paths' => [
                    $this->root . '/a.php',
                ],
                'exclude' => [],
                'semconv' => [],
            ],
            'origins' => [],
        ];

        $discovery = $factory->build($this->root, maxFileBytes: 5, maxTotalBytes: 5);
        self::assertSame(['a.php'], $discovery->discover($configuration, $this->root, $this->root, $this->root));

        $this->expectException(RuntimeException::class);
        $factory->build($this->root, maxFileBytes: 4)->discover($configuration, $this->root, $this->root, $this->root);
    }
}
