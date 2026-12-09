<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\Inventory\InventoryNodeFinder;
use ItPack\DisenchantIt\Adapter\Inventory\InventoryNodeTraverserFactory;
use ItPack\DisenchantIt\Adapter\Inventory\InventoryNodeVisitor;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;

#[CoversClass(InventoryNodeFinder::class)]
#[CoversClass(InventoryNodeTraverserFactory::class)]
#[CoversClass(InventoryNodeVisitor::class)]
final class InventoryCollaboratorsTest extends Unit
{
    public function testFinderSelectsNestedNodesByKind(): void
    {
        $nodes = new ParserFactory()->createForNewestSupportedVersion()->parse(
            '<?php class Example { function run($object) { '
                . 'foo("value"); $object->a(); $object?->b(); Example::c(); } }',
        );
        self::assertNotNull($nodes);
        $finder = new InventoryNodeFinder();

        self::assertCount(1, $finder->findClassLike(...$nodes));
        self::assertCount(1, $finder->findFuncCall(...$nodes));
        self::assertCount(1, $finder->findString(...$nodes));
        $calls = $finder->findMethodCall(...$nodes);
        self::assertCount(3, $calls);
        self::assertInstanceOf(MethodCall::class, $calls[0]);
        self::assertInstanceOf(NullsafeMethodCall::class, $calls[1]);
        self::assertInstanceOf(StaticCall::class, $calls[2]);
    }

    public function testFactoryTraversesNestedBlocks(): void
    {
        $nodes = new ParserFactory()->createForNewestSupportedVersion()->parse(
            '<?php namespace App; class Example { function run() { if (true) { while (false) {} } } }',
        );
        self::assertNotNull($nodes);
        self::assertCount(1, new InventoryNodeTraverserFactory()->build()->traverse($nodes));
    }

    public function testVisitorTracksDepthAndRejectsExcessiveNesting(): void
    {
        $nodes = new ParserFactory()->createForNewestSupportedVersion()->parse(
            '<?php function outer() { if (true) {} }',
        );
        self::assertNotNull($nodes);
        $visitor = new InventoryNodeVisitor(2);
        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($nodes);
        self::assertSame(2, $visitor->maxDepth);
        self::assertSame(0, $visitor->currentDepth);

        $limited = new NodeTraverser();
        $limited->addVisitor(new InventoryNodeVisitor(1));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Project inventory nesting limit exceeded.');
        $limited->traverse($nodes);
    }
}
