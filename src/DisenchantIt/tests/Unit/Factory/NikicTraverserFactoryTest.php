<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Factory;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Factory\NikicTraverserFactory;
use PhpParser\NodeTraverser;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(NikicTraverserFactory::class)]
final class NikicTraverserFactoryTest extends Unit
{
    public function testCreateBuildsFactory(): void
    {
        $factory = NikicTraverserFactory::create();

        $this->assertInstanceOf(NikicTraverserFactory::class, $factory);
    }

    public function testBuildReturnsTraverser(): void
    {
        $factory = NikicTraverserFactory::create();

        $this->assertInstanceOf(NodeTraverser::class, $factory->build());
    }
}
