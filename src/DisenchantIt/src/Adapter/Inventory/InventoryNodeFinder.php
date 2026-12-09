<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Adapter\Inventory;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;

final readonly class InventoryNodeFinder implements InventoryNodeFinderInterface
{
    public function __construct(
        private NodeFinder $nodeFinder = new NodeFinder(),
    ) {
    }

    /**
     * @return array<FuncCall>
     */
    public function findFuncCall(Node ...$nodes): array
    {
        return $this->nodeFinder
            ->findInstanceOf($nodes, FuncCall::class);
    }

    /**
     * @return array<String_>
     */
    public function findString(Node ...$nodes): array
    {
        return $this->nodeFinder
            ->findInstanceOf($nodes, String_::class);
    }

    /**
     * @return array<ClassLike>
     */
    public function findClassLike(Node ...$nodes): array
    {
        return $this->nodeFinder
            ->findInstanceOf($nodes, ClassLike::class);
    }

    /**
     * @return array<Node>
     */
    public function findMethodCall(Node ...$nodes): array
    {
        return $this->nodeFinder
            ->find(
                $nodes,
                static fn (Node $node): bool => $node instanceof MethodCall
                    || $node instanceof NullsafeMethodCall
                    || $node instanceof StaticCall,
            );
    }
}
