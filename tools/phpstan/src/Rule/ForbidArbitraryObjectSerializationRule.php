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
 * Arbitrary PHP object serialization is prohibited (RunIt AGENTS.md, M13.2):
 * `serialize()` / `unserialize()` of opaque objects is a data-exfiltration and
 * stability risk. Explicit, deterministic normalization (the `*->normalize()`
 * value objects and the snapshot/serialization ports) is the supported path.
 *
 * @implements Rule<Node\Expr\FuncCall>
 */
final class ForbidArbitraryObjectSerializationRule extends AbstractSrcRule implements Rule
{
    /**
     * @return class-string<Node\Expr\FuncCall>
     */
    public function getNodeType(): string
    {
        return Node\Expr\FuncCall::class;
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

        $name = $node->name;

        if (!$name instanceof Node\Name) {
            return [];
        }

        $function = strtolower($name->toString());

        if (!in_array($function, ['serialize', 'unserialize'], true)) {
            return [];
        }

        $message = 'Arbitrary object serialization via %s() is forbidden; '
            .'use deterministic normalization instead (RunIt M13.2).';

        return [RuleErrorBuilder::message(sprintf($message, $function))
            ->identifier('runit.forbidSerialization')
            ->build()];
    }
}
