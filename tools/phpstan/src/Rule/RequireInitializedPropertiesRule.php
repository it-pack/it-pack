<?php

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Rule;

use ItPack\ToolsPhpstan\Support\AbstractSrcRule;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\ShouldNotHappenException;

/**
 * Properties must be initialized: either declared `readonly`, given a default
 * value, or assigned through `$this->property = ...` somewhere in the class
 * (typically the constructor). Uninitialized properties are a defect class
 * PHPStan's `checkUninitializedProperties` reports globally; this src-scoped
 * variant enforces the same intent for the library without flagging PHPUnit
 * fixtures whose properties are populated in `setUp()` (RunIt M13.2).
 *
 * @implements Rule<Node\Stmt\Class_>
 */
final class RequireInitializedPropertiesRule extends AbstractSrcRule implements Rule
{
    /**
     * @return class-string<Node\Stmt\Class_>
     */
    public function getNodeType(): string
    {
        return Node\Stmt\Class_::class;
    }

    /**
     * @return list<IdentifierRuleError>
     *
     * @throws ShouldNotHappenException
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (!$this->isInSrc($scope)) {
            return [];
        }

        $uninitialized = $this->collectUninitialized($node);

        if ([] === $uninitialized) {
            return [];
        }

        return $this->buildErrors($this->applyAssignments($uninitialized, $node));
    }

    /**
     * @return array<string, true>
     */
    private function collectUninitialized(Node\Stmt\Class_ $node): array
    {
        $uninitialized = [];

        foreach ($node->getProperties() as $property) {
            if ($property->isStatic() || $property->isReadonly() || null === $property->type) {
                continue;
            }

            foreach ($property->props as $prop) {
                if (null === $prop->default) {
                    $uninitialized[$prop->name->name] = true;
                }
            }
        }

        // Note: trait initialization is not detected because trait methods
        // are not part of the class's AST in PHP-Parser. Properties initialized
        // by trait constructors may be falsely reported. Add explicit exemptions
        // in configuration if needed.

        return $uninitialized;
    }

    /**
     * @param array<string, true> $uninitialized
     *
     * @return array<string, true>
     */
    private function applyAssignments(array $uninitialized, Node\Stmt\Class_ $node): array
    {
        foreach ($this->findAssignments($node) as $assignment) {
            $target = $assignment->var;

            if (!$target instanceof Node\Expr\PropertyFetch) {
                continue;
            }

            if (!$target->var instanceof Node\Expr\Variable || 'this' !== $target->var->name) {
                continue;
            }

            if ($target->name instanceof Node\Identifier) {
                unset($uninitialized[$target->name->name]);
            }
        }

        return $uninitialized;
    }

    /**
     * @param array<string, true> $uninitialized
     *
     * @return list<IdentifierRuleError>
     */
    private function buildErrors(array $uninitialized): array
    {
        $errors = [];

        foreach (array_keys($uninitialized) as $name) {
            $errors[] = RuleErrorBuilder::message(sprintf(
                'Property $%s may be uninitialized; assign it in the constructor or declare it readonly (RunIt M13.2).',
                $name,
            ))->identifier('runit.requireInitializedProperty')->build();
        }

        return $errors;
    }

    /**
     * Collects property-write assignments in the class body while skipping nested
     * class-like bodies (including anonymous classes), so a nested class's own
     * `$this` writes cannot clear the enclosing class's uninitialized entries.
     *
     * @return list<Node\Expr\Assign|Node\Expr\AssignRef|Node\Expr\AssignOp\Coalesce>
     */
    private function findAssignments(Node\Stmt\Class_ $node): array
    {
        $visitor = new class extends NodeVisitorAbstract {
            /**
             * @var list<Node\Expr\Assign|Node\Expr\AssignRef|Node\Expr\AssignOp\Coalesce>
             */
            public array $assignments = [];

            public function enterNode(Node $node): ?int
            {
                if ($node instanceof Node\Stmt\ClassLike) {
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }

                if ($node instanceof Node\Expr\Assign
                    || $node instanceof Node\Expr\AssignRef
                    || $node instanceof Node\Expr\AssignOp\Coalesce) {
                    $this->assignments[] = $node;
                }

                return null;
            }
        };

        new NodeTraverser($visitor)->traverse($node->stmts ?? []);

        return $visitor->assignments;
    }
}
