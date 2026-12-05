<?php

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Rule;

use ItPack\ToolsPhpstan\Support\AbstractSrcRule;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\ShouldNotHappenException;

/**
 * Requires every library source file to declare `declare(strict_types=1)`.
 *
 * The check runs once per file (via `FileNode`) so files without a namespace
 * declaration are covered too. Detection uses PHP's token stream rather than
 * matching raw source text, so commented-out or string-embedded directives are
 * ignored while valid whitespace and comments around the directive are accepted.
 *
 * @implements Rule<FileNode>
 */
final class RequireExplicitStrictTypesRule extends AbstractSrcRule implements Rule
{
    /**
     * @return class-string<FileNode>
     */
    public function getNodeType(): string
    {
        return FileNode::class;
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

        $file = $scope->getFile();
        $content = @file_get_contents($file);

        if (false === $content) {
            return [];
        }

        if ($this->hasStrictTypes($content)) {
            return [];
        }

        return [RuleErrorBuilder::message(
            'Missing `declare(strict_types=1)`; every library file must enable strict typing (RunIt M13.2).',
        )->identifier('runit.requireStrictTypes')->build()];
    }

    private function hasStrictTypes(string $content): bool
    {
        $tokens = token_get_all($content);
        $total = count($tokens);

        foreach ($tokens as $i => $iValue) {
            $token = $iValue;

            if (!is_array($token) || T_DECLARE !== $token[0]) {
                continue;
            }

            if ($this->declareHasStrictTypes($tokens, $i, $total)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function declareHasStrictTypes(array $tokens, int $start, int $total): bool
    {
        $end = $this->findDeclareParenEnd($tokens, $start, $total);

        if (null === $end) {
            return false;
        }

        return $this->sliceHasStrictTypes($tokens, $start + 1, $end);
    }

    /**
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function findDeclareParenEnd(array $tokens, int $start, int $total): ?int
    {
        $depth = 0;

        for ($j = $start + 1; $j < $total; ++$j) {
            $token = $tokens[$j];

            if (!is_string($token)) {
                continue;
            }

            if ('(' === $token) {
                ++$depth;
            }

            if (')' === $token) {
                --$depth;

                if (0 === $depth) {
                    return $j;
                }
            }
        }

        return null;
    }

    /**
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function sliceHasStrictTypes(array $tokens, int $from, int $to): bool
    {
        $sawStrictTypes = false;
        $expectValue = false;

        for ($i = $from; $i < $to; ++$i) {
            $token = $tokens[$i];

            if (is_string($token)) {
                if ('=' === $token && $sawStrictTypes) {
                    $expectValue = true;
                }

                continue;
            }

            if ($this->isIgnorableToken($token)) {
                continue;
            }

            if (T_STRING === $token[0] && 'strict_types' === strtolower($token[1])) {
                $sawStrictTypes = true;

                continue;
            }

            if ($expectValue && T_LNUMBER === $token[0] && 1 === (int) $token[1]) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{0: int, 1: string, 2: int} $token
     */
    private function isIgnorableToken(array $token): bool
    {
        return T_WHITESPACE === $token[0] || T_COMMENT === $token[0] || T_DOC_COMMENT === $token[0];
    }
}
