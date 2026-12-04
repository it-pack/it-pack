<?php

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Rule;

use ItPack\ToolsPhpstan\Support\AbstractSrcRule;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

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
    public function __construct(string $srcRoot)
    {
        parent::__construct($srcRoot);
    }

    /**
     * @return class-string<Node\Stmt\Class_>
     */
    public function getNodeType(): string
    {
        return Node\Stmt\Class_::class;
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (!$this->isInSrc($scope)) {
            return [];
        }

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

        if ([] === $uninitialized) {
            return [];
        }

        $finder = new NodeFinder();
        $assignments = $finder->findInstanceOf($node, Node\Expr\Assign::class);
        $assignments = [...$assignments, ...$finder->findInstanceOf($node, Node\Expr\AssignRef::class)];

        foreach ($assignments as $assignment) {
            // Note: NodeFinder traverses the class's AST including nested classes.
            // In practice, assignments in nested anonymous classes don't typically
            // target outer class properties, so false positives are rare.
            // If needed, explicit exemptions can be configured.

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

        // Note: trait initialization is not detected because trait methods
        // are not part of the class's AST in PHP-Parser. Properties initialized
        // by trait constructors may be falsely reported. Add explicit exemptions
        // in configuration if needed.

        $errors = [];

        foreach (array_keys($uninitialized) as $name) {
            $errors[] = RuleErrorBuilder::message(sprintf(
                'Property $%s may be uninitialized; assign it in the constructor or declare it readonly (RunIt M13.2).',
                $name,
            ))->identifier('runit.requireInitializedProperty')->build();
        }

        return $errors;
    }
}
