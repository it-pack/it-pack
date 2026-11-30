<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Adapter\Grouping;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\Grouping\CompositeConstantPlacementStrategy;
use ItPack\DisenchantIt\Contract\Grouping\ConstantPlacementStrategyInterface;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralKind;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralRole;
use ItPack\DisenchantIt\ValueObject\Literal\StringLiteral;
use ItPack\DisenchantIt\ValueObject\Rewrite\ConstantPlacement;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(CompositeConstantPlacementStrategy::class)]
final class CompositeConstantPlacementStrategyTest extends Unit
{
    private function placement(string $className = 'C'): ConstantPlacement
    {
        return new ConstantPlacement($className, 'FOO', 'x', LiteralKind::String->value, []);
    }

    private function strategy(bool $supports, ?ConstantPlacement $placement = null): ConstantPlacementStrategyInterface
    {
        return new readonly class (
            $supports,
            $placement ?? $this->placement(),
        ) implements ConstantPlacementStrategyInterface {
            public function __construct(
                private bool $supports,
                private ConstantPlacement $placement,
            ) {
            }

            public function supports(int $distinctClassCount): bool
            {
                return $this->supports;
            }

            public function decide(array $occurrences): array
            {
                return [$this->placement];
            }
        };
    }

    public function testSupportsReturnsTrueWhenAnyStrategySupports(): void
    {
        $composite = new CompositeConstantPlacementStrategy([
            $this->strategy(false),
            $this->strategy(true),
        ]);

        $this->assertTrue($composite->supports(2));
    }

    public function testSupportsReturnsFalseWhenNoStrategySupports(): void
    {
        $composite = new CompositeConstantPlacementStrategy([
            $this->strategy(false),
            $this->strategy(false),
        ]);

        $this->assertFalse($composite->supports(2));
    }

    public function testSupportsShortCircuitsOnFirstMatch(): void
    {
        $composite = new CompositeConstantPlacementStrategy([
            $this->strategy(true),
            $this->strategy(true),
        ]);

        $this->assertTrue($composite->supports(1));
    }

    public function testDecideReturnsFirstSupportingStrategyResult(): void
    {
        $first = $this->placement('First');
        $second = $this->placement('Second');
        $composite = new CompositeConstantPlacementStrategy([
            $this->strategy(true, $first),
            $this->strategy(true, $second),
        ]);

        $result = $composite->decide([
            new StringLiteral('x', 1, LiteralRole::Unclassified, 'C', 'm'),
        ]);

        $this->assertSame([$first], $result);
    }

    public function testDecideReturnsEmptyWhenNoStrategySupports(): void
    {
        $composite = new CompositeConstantPlacementStrategy([
            $this->strategy(false),
            $this->strategy(false),
        ]);

        $result = $composite->decide([
            new StringLiteral('x', 1, LiteralRole::Unclassified, 'C', 'm'),
        ]);

        $this->assertSame([], $result);
    }
}
