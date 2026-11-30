<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Adapter\SemConv;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\SemConv\SemConvCollector;
use ItPack\DisenchantIt\Contract\SemConv\SemConvCollectorInterface;
use ItPack\DisenchantIt\Contract\SemConv\SemConvStoreInterface;
use ItPack\DisenchantIt\Exception\SemConvCollisionException;
use ItPack\DisenchantIt\ValueObject\Rewrite\ConstantPlacement;
use ItPack\DisenchantIt\ValueObject\SemConv\SemConvConfig;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(SemConvCollector::class)]
final class SemConvCollectorTest extends Unit
{
    public function testCollectRendersPlacements(): void
    {
        $config = new SemConvConfig(interfaceName: 'SemConv', namespace: 'App');

        $collector = new SemConvCollector($config);

        $placement = new ConstantPlacement(
            className: 'C',
            constantName: 'FOO',
            value: 'x',
            type: 'string',
            occurrences: [],
        );

        $source = $collector->collect([$placement]);

        $this->assertStringContainsString('FOO', $source);
        $this->assertStringContainsString("'x'", $source);
    }

    public function testCollisionThrowsException(): void
    {
        $config = new SemConvConfig(interfaceName: 'SemConv', namespace: 'App');

        $collector = new SemConvCollector($config);

        $placement1 = new ConstantPlacement(
            className: 'C',
            constantName: 'FOO',
            value: 'x',
            type: 'string',
            occurrences: [],
        );
        $placement2 = new ConstantPlacement(
            className: 'D',
            constantName: 'FOO',
            value: 'y',
            type: 'string',
            occurrences: [],
        );

        $this->expectException(SemConvCollisionException::class);
        $collector->collect([$placement1, $placement2]);
    }

    public function testImplementsInterface(): void
    {
        $config = new SemConvConfig(interfaceName: 'SemConv', namespace: 'App');

        $this->assertInstanceOf(SemConvCollectorInterface::class, new SemConvCollector($config));
    }

    public function testStoreIsOptional(): void
    {
        $config = new SemConvConfig(interfaceName: 'SemConv', namespace: 'App');

        $collector = new SemConvCollector($config);

        $placement = new ConstantPlacement(
            className: 'C',
            constantName: 'BAR',
            value: '1',
            type: 'int',
            occurrences: [],
        );

        $source = $collector->collect([$placement]);

        $this->assertStringContainsString('BAR', $source);
    }

    public function testStoreLoadAndSaveIntegration(): void
    {
        $config = new SemConvConfig(interfaceName: 'SemConv', namespace: 'App');

        $existingSource = "<?php\n\ninterface SemConv {\n    public const string FOO = 'x';\n}\n";

        $store = $this->createMock(SemConvStoreInterface::class);
        $store->method('load')->willReturn($existingSource);
        $store->expects($this->once())->method('save')->with($this->stringContains('BAR'));

        $collector = new SemConvCollector($config, $store);

        $placement = new ConstantPlacement(
            className: 'C',
            constantName: 'BAR',
            value: '1',
            type: 'int',
            occurrences: [],
        );

        $source = $collector->collect([$placement]);

        $this->assertStringContainsString('BAR', $source);
    }

    public function testExistingSourceIsParsed(): void
    {
        $config = new SemConvConfig(interfaceName: 'SemConv', namespace: 'App');

        $collector = new SemConvCollector($config);

        $existingSource = "<?php\n\ninterface SemConv {\n"
            . "    public const int MASK = 31;\n"
            . "    public const string NAME = 'foo';\n"
            . "}\n";

        $placement = new ConstantPlacement(
            className: 'C',
            constantName: 'NEW',
            value: 'value',
            type: 'string',
            occurrences: [],
        );

        $source = $collector->collect([$placement], existingSource: $existingSource);

        $this->assertStringContainsString('MASK', $source);
        $this->assertStringContainsString('NAME', $source);
        $this->assertStringContainsString('NEW', $source);
    }

    public function testNullExistingSourceReturnsEmptyEntries(): void
    {
        $config = new SemConvConfig(interfaceName: 'SemConv', namespace: 'App');

        $collector = new SemConvCollector($config);

        $placement = new ConstantPlacement(
            className: 'C',
            constantName: 'ONLY',
            value: 'only',
            type: 'string',
            occurrences: [],
        );

        $source = $collector->collect([$placement]);

        $this->assertStringContainsString('ONLY', $source);
    }
}
