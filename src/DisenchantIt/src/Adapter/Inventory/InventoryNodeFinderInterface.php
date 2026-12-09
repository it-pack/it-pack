<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Adapter\Inventory;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;

interface InventoryNodeFinderInterface
{
    /**
     * @return array<FuncCall>
     */
    public function findFuncCall(Node ...$nodes): array;

    /**
     * @return array<String_>
     */
    public function findString(Node ...$nodes): array;

    /**
     * @return array<ClassLike>
     */
    public function findClassLike(Node ...$nodes): array;

    /**
     * @return array<Node>
     */
    public function findMethodCall(Node ...$nodes): array;
}
