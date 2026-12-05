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
 * Guard-clause / early-return style is required over `else` / `elseif`. Branching
 * that funnels through an `else` hides the primary flow behind a secondary one
 * and is a recurring source of the silent-wrong defects this codebase guards
 * against (e.g. S7 lifecycle matrix drift). Convert to an early return, a
 * separate `if`, or a `match`.
 *
 * Registered once per node type (`Else_`, `ElseIf_`).
 *
 * @implements Rule<Node>
 */
final class ForbidElseRule extends AbstractSrcRule implements Rule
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

        return [RuleErrorBuilder::message(
            'Avoid `else` / `elseif`;'
            .' use an early return, a separate `if`, a `match` or a ternary operator (RunIt T3.1).',
        )->identifier('runit.forbidElse')->build()];
    }
}
