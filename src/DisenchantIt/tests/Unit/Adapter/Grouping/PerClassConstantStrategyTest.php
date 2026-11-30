<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Adapter\Grouping;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\Grouping\PerClassConstantStrategy;
use ItPack\DisenchantIt\Contract\Grouping\ConstantPlacementFactoryInterface;
use ItPack\DisenchantIt\Contract\Naming\ConstantNameResolverInterface;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralKind;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralRole;
use ItPack\DisenchantIt\ValueObject\Literal\StringLiteral;
use ItPack\DisenchantIt\ValueObject\Rewrite\ConstantPlacement;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(PerClassConstantStrategy::class)]
final class PerClassConstantStrategyTest extends Unit
{
    private function factory(): ConstantPlacementFactoryInterface
    {
        return new class () implements ConstantPlacementFactoryInterface {
            public function build(
                string $className,
                string $constantName,
                string $value,
                string $type,
                array $occurrences,
            ): ConstantPlacement {
                return new ConstantPlacement($className, $constantName, $value, $type, $occurrences);
            }
        };
    }

    private function resolver(): ConstantNameResolverInterface
    {
        return new class () implements ConstantNameResolverInterface {
            public function resolve(object $lit): string
            {
                return 'RESOLVED';
            }
        };
    }

    private function lit(string $className, string $value = 'x'): StringLiteral
    {
        return new StringLiteral($value, 1, LiteralRole::Unclassified, $className, 'm');
    }

    public function testSupportsTrueWhenMoreThanOneClass(): void
    {
        $strategy = new PerClassConstantStrategy($this->factory(), $this->resolver());

        $this->assertTrue($strategy->supports(2));
        $this->assertTrue($strategy->supports(3));
    }

    public function testSupportsFalseWhenOneOrZeroClass(): void
    {
        $strategy = new PerClassConstantStrategy($this->factory(), $this->resolver());

        $this->assertFalse($strategy->supports(1));
        $this->assertFalse($strategy->supports(0));
    }

    public function testDecideReturnsEmptyForNoOccurrences(): void
    {
        $strategy = new PerClassConstantStrategy($this->factory(), $this->resolver());

        $this->assertSame([], $strategy->decide([]));
    }

    public function testDecideBuildsOnePlacementPerClass(): void
    {
        $strategy = new PerClassConstantStrategy($this->factory(), $this->resolver());

        $result = $strategy->decide([
            $this->lit('ClassA'),
            $this->lit('ClassB'),
            $this->lit('ClassA'),
        ]);

        $this->assertCount(2, $result);
        $this->assertSame('ClassA', $result[0]->className);
        $this->assertSame('ClassB', $result[1]->className);
        $this->assertSame('RESOLVED', $result[0]->constantName);
        $this->assertSame(LiteralKind::String->value, $result[0]->type);
    }

    public function testDecideGroupsOccurrencesByClass(): void
    {
        $strategy = new PerClassConstantStrategy($this->factory(), $this->resolver());

        $result = $strategy->decide([
            $this->lit('ClassA'),
            $this->lit('ClassA'),
            $this->lit('ClassB'),
        ]);

        $this->assertCount(2, $result);
        $this->assertCount(2, $result[0]->occurrences);
        $this->assertCount(1, $result[1]->occurrences);
    }
}
