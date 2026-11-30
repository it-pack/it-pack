<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Factory;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Factory\NikicParserFactory;
use PhpParser\Parser;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(NikicParserFactory::class)]
final class NikicParserFactoryTest extends Unit
{
    public function testCreateBuildsFactory(): void
    {
        $factory = NikicParserFactory::create();

        $this->assertInstanceOf(NikicParserFactory::class, $factory);
    }

    public function testBuildReturnsParser(): void
    {
        $factory = NikicParserFactory::create();

        $this->assertInstanceOf(Parser::class, $factory->build());
    }
}
