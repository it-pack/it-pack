<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Adapter\Inventory;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Switch_;
use PhpParser\Node\Stmt\TraitUseAdaptation;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\Node\Stmt\While_;
use PhpParser\NodeVisitor as PhpParserNodeVisitor;
use RuntimeException;

final class InventoryNodeVisitor implements PhpParserNodeVisitor
{
    public int $maxDepth = 0;

    public int $currentDepth = 0;

    public function __construct(
        public int $limit,
    ) {
    }

    public function enterNode(Node $node): int|null
    {
        if ($this->isBlock($node)) {
            $this->currentDepth++;
            if ($this->currentDepth > $this->maxDepth) {
                $this->maxDepth = $this->currentDepth;
            }
            if ($this->currentDepth > $this->limit) {
                throw new RuntimeException('Project inventory nesting limit exceeded.');
            }
        }
        return null;
    }

    public function leaveNode(Node $node): Node|int|array|null
    {
        if ($this->isBlock($node)) {
            $this->currentDepth--;
        }

        return null;
    }

    public function beforeTraverse(array $nodes): array|null
    {
        return null;
    }

    public function afterTraverse(array $nodes): array|null
    {
        return null;
    }

    private function isBlock(Node $node): bool
    {
        return $node instanceof ClassLike
            || $node instanceof Function_
            || $node instanceof If_
            || $node instanceof For_
            || $node instanceof Foreach_
            || $node instanceof While_
            || $node instanceof Do_
            || $node instanceof Switch_
            || $node instanceof TryCatch
            || $node instanceof Namespace_
            || $node instanceof TraitUseAdaptation;
    }
}
