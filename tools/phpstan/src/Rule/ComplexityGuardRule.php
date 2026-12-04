<?php

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Rule;

use ItPack\ToolsPhpstan\Support\AbstractSrcRule;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Guards against runaway control-flow complexity in `src/`.
 *
 * It counts branch-bearing nodes (if/elseif/else, switch/case, loops, try/catch,
 * ternary, coalesce, match arms) as a proxy for cognitive complexity. A method
 * whose count exceeds `$threshold` is flagged. The threshold is tuned to the
 * current worst offender, so the rule is a *regression guard*: today nothing is
 * flagged, but a newly-added over-complex method is caught before it merges.
 *
 * This complements the existing "no else/switch" convention: that discipline
 * already keeps most methods small, and this rule catches the ones that still
 * grow.
 *
 * @implements Rule<Node\Stmt\ClassMethod>
 */
final class ComplexityGuardRule extends AbstractSrcRule implements Rule
{
    public function __construct(string $srcRoot, private readonly int $threshold)
    {
        parent::__construct($srcRoot);
    }

    /**
     * @return class-string<Node\Stmt\ClassMethod>
     */
    public function getNodeType(): string
    {
        return Node\Stmt\ClassMethod::class;
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (!$this->isInSrc($scope)) {
            return [];
        }

        $complexity = $this->complexity($node);

        if ($complexity <= $this->threshold) {
            return [];
        }

        return [RuleErrorBuilder::message(sprintf(
            'Method %s has control-flow complexity %d (threshold %d). '
            .'Extract a helper or simplify the branch structure (RunIt P3, T3.2).',
            $node->name->name ?? 'anonymous',
            $complexity,
            $this->threshold,
        ))->identifier('runit.complexity')->build()];
    }

    private function complexity(Node\Stmt\ClassMethod $method): int
    {
        $total = 0;

        // Use a custom traversal to avoid counting branches in nested class bodies
        // (e.g., anonymous classes returned from the method).
        $this->traverseForComplexity($method->stmts ?? [], $total);

        return $total;
    }

    /**
     * @param array<Node> $stmts
     */
    private function traverseForComplexity(array $stmts, int &$total): void
    {
        foreach ($stmts as $stmt) {
            // Skip nested class bodies - they are separate scopes
            if ($stmt instanceof Node\Stmt\Class_ || $stmt instanceof Node\Stmt\Interface_
                || $stmt instanceof Node\Stmt\Trait_ || $stmt instanceof Node\Stmt\Enum_) {
                continue;
            }
            $total += self::branchWeight($stmt);

            // Recursively traverse child nodes
            if ($stmt instanceof Node\Stmt\If_) {
                /** @var array<Node> $stmts */
                $stmts = $stmt->stmts ?? [];
                $this->traverseForComplexity($stmts, $total);
                /** @var array<Node> $elseifs */
                $elseifs = $stmt->elseif ?? [];
                $this->traverseForComplexity($elseifs, $total);
                if (null !== $stmt->else) {
                    /** @var array<Node> $elseStmts */
                    $elseStmts = $stmt->else->stmts ?? [];
                    $this->traverseForComplexity($elseStmts, $total);
                }
            } elseif ($stmt instanceof Node\Stmt\Foreach_) {
                /** @var array<Node> $stmts */
                $stmts = $stmt->stmts ?? [];
                $this->traverseForComplexity($stmts, $total);
            } elseif ($stmt instanceof Node\Stmt\For_) {
                /** @var array<Node> $stmts */
                $stmts = $stmt->stmts ?? [];
                $this->traverseForComplexity($stmts, $total);
            } elseif ($stmt instanceof Node\Stmt\While_) {
                /** @var array<Node> $stmts */
                $stmts = $stmt->stmts ?? [];
                $this->traverseForComplexity($stmts, $total);
            } elseif ($stmt instanceof Node\Stmt\Do_) {
                /** @var array<Node> $stmts */
                $stmts = $stmt->stmts ?? [];
                $this->traverseForComplexity($stmts, $total);
            } elseif ($stmt instanceof Node\Stmt\Switch_) {
                foreach ($stmt->cases as $case) {
                    /** @var array<Node> $caseStmts */
                    $caseStmts = $case->stmts ?? [];
                    $this->traverseForComplexity($caseStmts, $total);
                }
            } elseif ($stmt instanceof Node\Stmt\TryCatch) {
                /** @var array<Node> $stmts */
                $stmts = $stmt->stmts ?? [];
                $this->traverseForComplexity($stmts, $total);
                foreach ($stmt->catches as $catch) {
                    /** @var array<Node> $catchStmts */
                    $catchStmts = $catch->stmts ?? [];
                    $this->traverseForComplexity($catchStmts, $total);
                }
            } elseif ($stmt instanceof Node\Expr\Match_) {
                foreach ($stmt->arms as $arm) {
                    /** @var Node\Expr|null $body */
                    $body = $arm->body;
                    if (null !== $body) {
                        $this->traverseForComplexity([$body], $total);
                    }
                }
            } elseif (method_exists($stmt, 'getSubNodeNames')) {
                // Generic traversal for other nodes with sub-nodes
                /** @var array<string> $subNodeNames */
                $subNodeNames = $stmt->getSubNodeNames();
                foreach ($subNodeNames as $name) {
                    $child = $stmt->{$name};
                    if (is_array($child)) {
                        /** @var array<Node> $childArray */
                        $childArray = $child;
                        $this->traverseForComplexity($childArray, $total);
                    } elseif ($child instanceof Node) {
                        $this->traverseForComplexity([$child], $total);
                    }
                }
            }
        }
    }

    private static function branchWeight(Node $node): int
    {
        return match (true) {
            $node instanceof Node\Stmt\If_,
            $node instanceof Node\Stmt\ElseIf_,
            $node instanceof Node\Stmt\Else_,
            $node instanceof Node\Stmt\Switch_,
            $node instanceof Node\Stmt\Case_,
            $node instanceof Node\Stmt\While_,
            $node instanceof Node\Stmt\Do_,
            $node instanceof Node\Stmt\Foreach_,
            $node instanceof Node\Stmt\For_,
            $node instanceof Node\Stmt\TryCatch,
            $node instanceof Node\Stmt\Catch_,
            $node instanceof Node\Expr\Ternary,
            $node instanceof Node\Expr\BinaryOp\Coalesce,
            $node instanceof Node\Expr\Match_ => 1,
            $node instanceof Node\MatchArm => 1,
            default => 0,
        };
    }
}
