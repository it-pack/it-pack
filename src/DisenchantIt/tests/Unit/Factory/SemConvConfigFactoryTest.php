<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Factory;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Factory\SemConvConfigFactory;
use ItPack\DisenchantIt\ValueObject\SemConv\SemConvConfig;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(SemConvConfigFactory::class)]
final class SemConvConfigFactoryTest extends Unit
{
    public function testCreateBuildsFactory(): void
    {
        $factory = SemConvConfigFactory::create();

        $this->assertInstanceOf(SemConvConfigFactory::class, $factory);
    }

    public function testBuildReturnsSemConvConfigWithDefaults(): void
    {
        $factory = SemConvConfigFactory::create();

        $config = $factory->build();

        $this->assertInstanceOf(SemConvConfig::class, $config);
    }
}
