<?php

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Rule;

use ItPack\ToolsPhpstan\Support\AbstractSrcRule;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\ShouldNotHappenException;

/**
 * Assignment to a static property is forbidden mutable static state (RunIt
 * AGENTS.md, M13.2). Readonly static properties are initialised once and are
 * therefore exempt.
 *
 * @implements Rule<Node>
 */
final class NoMutableStaticAssignmentRule extends AbstractSrcRule implements Rule
{
    /** @var class-string<Node> */
    private string $nodeType;

    /**
     * @param class-string<Node> $nodeType
     */
    public function __construct(string $nodeType, string $srcRoot)
    {
        parent::__construct($srcRoot);
        $this->nodeType = $nodeType;
    }

    /**
     * @return class-string<Node>
     */
    public function getNodeType(): string
    {
        return $this->nodeType;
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

        if (!$node instanceof Node\Expr\Assign && !$node instanceof Node\Expr\AssignRef) {
            return [];
        }

        $var = $node->var;

        // Unwrap array dimension targets: $obj::$prop[$key] = $value
        // results in nested ArrayDimFetch nodes wrapping a StaticPropertyFetch.
        // Follow every dimension until the base target is reached.
        while ($var instanceof Node\Expr\ArrayDimFetch) {
            $var = $var->var;
        }

        if (!$var instanceof Node\Expr\StaticPropertyFetch) {
            return [];
        }

        return [RuleErrorBuilder::message(
            'Assignment to a static property is forbidden; mutable static state is prohibited (RunIt M13.2).',
        )->identifier('runit.noMutableStatic.assignment')->build()];
    }
}
