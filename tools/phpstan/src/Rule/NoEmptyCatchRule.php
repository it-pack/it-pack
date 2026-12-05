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
 * Swallowing exceptions via an empty `catch` block is forbidden (RunIt ADR-008,
 * M13.2): the original failure must be preserved, reported, or rethrown. An
 * intentional ignore must be explicit and documented through a reporter call,
 * which is impossible in an empty block.
 *
 * A comment-only body is still treated as empty (the `Nop` statements are
 * ignored). The single documented escape hatch is an explicit
 * `@runit-allow-empty-catch` marker in the body, reserved for last-resort sinks
 * where no independent reporting path remains; it must be justified in the
 * adjacent comment.
 *
 * @implements Rule<Node\Stmt\Catch_>
 */
final class NoEmptyCatchRule extends AbstractSrcRule implements Rule
{
    private const string EXEMPTION_MARKER = '@runit-allow-empty-catch';

    /**
     * @return class-string<Node\Stmt\Catch_>
     */
    public function getNodeType(): string
    {
        return Node\Stmt\Catch_::class;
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

        // A body that only contains `Nop` statements (e.g. comments) is still
        // an empty catch block; any other statement counts as real handling.
        $exempt = false;

        foreach ($node->stmts as $stmt) {
            if (!$stmt instanceof Node\Stmt\Nop) {
                return [];
            }

            foreach ($stmt->getComments() as $comment) {
                if (str_contains($comment->getText(), self::EXEMPTION_MARKER)) {
                    $exempt = true;
                }
            }
        }

        if ($exempt) {
            return [];
        }

        return [RuleErrorBuilder::message(
            'Empty catch block silently swallows the exception; handle, report, or rethrow it (RunIt M13.2).',
        )->identifier('runit.noEmptyCatch')->build()];
    }
}
