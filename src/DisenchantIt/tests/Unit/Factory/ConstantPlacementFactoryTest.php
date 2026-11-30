<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Factory;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Factory\ConstantPlacementFactory;
use ItPack\DisenchantIt\ValueObject\Rewrite\ConstantPlacement;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ConstantPlacementFactory::class)]
final class ConstantPlacementFactoryTest extends Unit
{
    public function testCreateReturnsSelf(): void
    {
        $factory = ConstantPlacementFactory::create();

        $this->assertInstanceOf(ConstantPlacementFactory::class, $factory);
    }

    public function testBuildReturnsConstantPlacement(): void
    {
        $factory = ConstantPlacementFactory::create();

        $placement = $factory->build(
            className: 'C',
            constantName: 'FOO',
            value: 'x',
            type: 'string',
            occurrences: [],
        );

        $this->assertInstanceOf(ConstantPlacement::class, $placement);
        $this->assertSame('C', $placement->className);
        $this->assertSame('FOO', $placement->constantName);
        $this->assertSame('x', $placement->value);
        $this->assertSame('string', $placement->type);
    }
}
