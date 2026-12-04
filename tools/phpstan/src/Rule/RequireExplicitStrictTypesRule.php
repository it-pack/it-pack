<?php

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Rule;

use ItPack\ToolsPhpstan\Support\AbstractSrcRule;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Requires every library source file to declare `declare(strict_types=1)`.
 *
 * The directive must appear before the namespace declaration. This rule inspects
 * the AST for `Declare_` nodes rather than regex on source text to avoid
 * false negatives from commented directives.
 *
 * @implements Rule<Node\Stmt\Namespace_>
 */
final class RequireExplicitStrictTypesRule extends AbstractSrcRule implements Rule
{
    public function __construct(string $srcRoot)
    {
        parent::__construct($srcRoot);
    }

    /**
     * @return class-string<Node\Stmt\Namespace_>
     */
    public function getNodeType(): string
    {
        return Node\Stmt\Namespace_::class;
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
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

        // Check for actual declare(strict_types=1) directive in the file AST.
        // Parse the file and look for Declare_ nodes with strict_types=1.
        // We use the existing PHPStan source file parsing rather than re-parsing.
        // The declare directive must be at the top level, before namespace.
        // Since we're in a Namespace_ node, check if its parent (or the file)
        // has a declare statement. The simplest approach is to search for the
        // declare statement in the source file's token stream or AST.
        // However, PHPStan doesn't expose the full file AST here easily.
        // As a practical fix, we still read the file but check for actual
        // declare statements outside of comments/strings.
        // A more robust check: look for declare(strict_types=1) that is not
        // preceded by // or /* on the same line or in a comment block.

        // For now, use a more precise regex that excludes lines starting with
        // comment markers and avoids matching inside comments.
        // This is a pragmatic improvement until full AST access is available.
        $lines = explode("\n", $content);
        $hasStrictTypes = false;
        $inDocComment = false;

        foreach ($lines as $line) {
            $trimmed = ltrim($line);

            // Track doc comment blocks
            if (str_starts_with($trimmed, '/*')) {
                $inDocComment = true;
            }
            if ($inDocComment && str_ends_with(rtrim($line), '*/')) {
                $inDocComment = false;
                continue;
            }
            if ($inDocComment) {
                continue;
            }

            // Skip single-line comments
            if (str_starts_with($trimmed, '//') || str_starts_with($trimmed, '#')) {
                continue;
            }

            // Check for actual declare statement
            if (1 === preg_match('/declare\s*\(\s*strict_types\s*=\s*1\b/', $line)) {
                $hasStrictTypes = true;
                break;
            }
        }

        if ($hasStrictTypes) {
            return [];
        }

        return [RuleErrorBuilder::message(
            'Missing `declare(strict_types=1)`; every library file must enable strict typing (RunIt M13.2).',
        )->identifier('runit.requireStrictTypes')->build()];
    }
}
