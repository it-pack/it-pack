<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Factory;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\Grouping\CompositeConstantPlacementStrategy;
use ItPack\DisenchantIt\Adapter\Grouping\PerClassConstantStrategy;
use ItPack\DisenchantIt\Adapter\Grouping\SameClassConstantStrategy;
use ItPack\DisenchantIt\Contract\Grouping\ConstantPlacementFactoryInterface;
use ItPack\DisenchantIt\Contract\Grouping\ConstantPlacementStrategyFactoryInterface;
use ItPack\DisenchantIt\Contract\Naming\ConstantNameGeneratorInterface;
use ItPack\DisenchantIt\Contract\Naming\NumericNameGeneratorInterface;
use ItPack\DisenchantIt\Factory\ConstantPlacementStrategyFactory;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralInterface;
use ItPack\DisenchantIt\ValueObject\Rewrite\ConstantPlacement;
use ItPack\DisenchantIt\ValueObject\Rewrite\ConstantPlacementInterface;
use ItPack\DisenchantIt\ValueObject\Source\NamingContextInterface;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ConstantPlacementStrategyFactory::class)]
final class ConstantPlacementStrategyFactoryTest extends Unit
{
    private function factory(): ConstantPlacementStrategyFactory
    {
        return new ConstantPlacementStrategyFactory(
            new class () implements ConstantPlacementFactoryInterface {
                public function build(
                    string $className,
                    string $constantName,
                    string $value,
                    string $type,
                    array $occurrences,
                ): ConstantPlacementInterface {
                    return new ConstantPlacement(
                        $className,
                        $constantName,
                        $value,
                        $type,
                        $occurrences,
                    );
                }
            },
            new class () implements ConstantNameGeneratorInterface {
                public function generate(string $rawValue, ?string $fallbackHint = null): string
                {
                    return 'GEN';
                }
            },
            new class () implements NumericNameGeneratorInterface {
                public function generate(
                    LiteralInterface $lit,
                    ?NamingContextInterface $ctx = null,
                ): ?string {
                    return null;
                }
            },
        );
    }

    public function testCreateReturnsSelf(): void
    {
        $factory = ConstantPlacementStrategyFactory::create();

        $this->assertInstanceOf(ConstantPlacementStrategyFactory::class, $factory);
    }

    public function testBuildSameClassReturnsSameClassStrategy(): void
    {
        $strategy = $this->factory()->buildSameClass();

        $this->assertInstanceOf(SameClassConstantStrategy::class, $strategy);
        $this->assertTrue($strategy->supports(1));
        $this->assertFalse($strategy->supports(2));
    }

    public function testBuildPerClassReturnsPerClassStrategy(): void
    {
        $strategy = $this->factory()->buildPerClass();

        $this->assertInstanceOf(PerClassConstantStrategy::class, $strategy);
        $this->assertFalse($strategy->supports(1));
        $this->assertTrue($strategy->supports(2));
    }

    public function testBuildAutoReturnsComposite(): void
    {
        $strategy = $this->factory()->buildAuto();

        $this->assertInstanceOf(CompositeConstantPlacementStrategy::class, $strategy);
        $this->assertTrue($strategy->supports(1));
        $this->assertTrue($strategy->supports(2));
    }

    public function testFactoryImplementsInterface(): void
    {
        $this->assertInstanceOf(ConstantPlacementStrategyFactoryInterface::class, $this->factory());
    }
}
