<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Adapter\Inventory;

use ItPack\DisenchantIt\Contract\Inventory\ProjectSymbolInventoryInterface;
use PhpParser\NodeTraverser;

final class InventoryNodeTraverserFactory implements InventoryNodeTraverserFactoryInterface
{
    public function build(): NodeTraverser
    {
        $traverser = new NodeTraverser();
        $traverser->addVisitor(
            new InventoryNodeVisitor(
                ProjectSymbolInventoryInterface::MAX_NESTING,
            ),
        );

        return $traverser;
    }
}
