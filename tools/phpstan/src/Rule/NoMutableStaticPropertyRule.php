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
 * Mutable static state is forbidden (RunIt AGENTS.md, M13.2). A static property
 * must not be declared; static state is not permitted. Use instance properties,
 * class constants, or the service container for shared immutable values.
 *
 * @implements Rule<Node\Stmt\Property>
 */
final class NoMutableStaticPropertyRule extends AbstractSrcRule implements Rule
{
    /**
     * @return class-string<Node\Stmt\Property>
     */
    public function getNodeType(): string
    {
        return Node\Stmt\Property::class;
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

        if (!$node->isStatic()) {
            return [];
        }

        return [RuleErrorBuilder::message(
            'Static property is forbidden; mutable static state is prohibited (RunIt M13.2). Use an instance property, a class constant, or a service-container binding instead.',
        )->identifier('runit.noMutableStatic.property')->build()];
    }
}
