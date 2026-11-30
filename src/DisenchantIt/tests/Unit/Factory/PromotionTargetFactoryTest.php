<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Factory;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\Rewriting\CompositePromotionTarget;
use ItPack\DisenchantIt\Contract\Rewriting\PromotionTargetFactoryInterface;
use ItPack\DisenchantIt\Contract\Rewriting\PromotionTargetInterface;
use ItPack\DisenchantIt\Factory\PromotionTargetFactory;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(PromotionTargetFactory::class)]
final class PromotionTargetFactoryTest extends Unit
{
    public function testCreateBuildsFactory(): void
    {
        $factory = PromotionTargetFactory::create();

        $this->assertInstanceOf(PromotionTargetFactory::class, $factory);
    }

    public function testCreateWithFqcnConversion(): void
    {
        $factory = PromotionTargetFactory::create(convertFqcnToClassConst: true);

        $this->assertInstanceOf(PromotionTargetFactory::class, $factory);
    }

    public function testBuildReturnsCompositePromotionTarget(): void
    {
        $factory = PromotionTargetFactory::create();

        $target = $factory->build();

        $this->assertInstanceOf(PromotionTargetInterface::class, $target);
        $this->assertInstanceOf(CompositePromotionTarget::class, $target);
    }

    public function testBuildWithFqcnConversionReturnsComposite(): void
    {
        $factory = PromotionTargetFactory::create(convertFqcnToClassConst: true);

        $target = $factory->build();

        $this->assertInstanceOf(CompositePromotionTarget::class, $target);
    }

    public function testImplementsInterface(): void
    {
        $factory = PromotionTargetFactory::create();

        $this->assertInstanceOf(PromotionTargetFactoryInterface::class, $factory);
    }
}
