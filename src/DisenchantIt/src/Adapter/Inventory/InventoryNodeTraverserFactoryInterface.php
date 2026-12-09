<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Adapter\Inventory;

use PhpParser\NodeTraverser;

interface InventoryNodeTraverserFactoryInterface
{
    public function build(): NodeTraverser;
}
