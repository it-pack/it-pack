<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Adapter\SemConv;

use ItPack\DisenchantIt\Contract\Reporting\ExecutionRecorderInterface;
use ItPack\DisenchantIt\Contract\SemConv\SemConvAliasRewriterInterface;
use ItPack\DisenchantIt\ValueObject\Execution\DisenchantOccurrence;
use ItPack\DisenchantIt\ValueObject\Rewrite\ConstantPlacementInterface;
use ItPack\DisenchantIt\ValueObject\SemConv\SemConvConfigInterface;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\Parser;

/** Replaces only proven matching class-constant literal expressions. */
final class SemConvAliasRewriter implements SemConvAliasRewriterInterface
{
    public function __construct(
        private SemConvConfigInterface $config,
        private Parser $parser,
    ) {
    }

    /** @param list<ConstantPlacementInterface> $placements */
    public function rewrite(string $code, array $placements, ?ExecutionRecorderInterface $recorder = null): string
    {
        if ($placements === []) {
            return $code;
        }

        try {
            $statements = $this->parser->parse($code) ?? [];
        } catch (Error) {
            return $code;
        }

        $classes = [];
        foreach ($statements as $statement) {
            $scope = $statement instanceof Stmt\Namespace_ ? $statement->stmts : [$statement];
            foreach ($scope as $node) {
                if ($node instanceof Stmt\ClassLike && $node->name !== null) {
                    $classes[$node->name->toString()][] = $node;
                }
            }
        }

        /** @var array<int, array{int, string}> $edits */
        $edits = [];
        $positions = [];
        foreach ($placements as $placement) {
            $targets = $classes[$placement->className] ?? [];
            if (count($targets) !== 1) {
                if (count($targets) > 1 && $recorder !== null) {
                    $recorder->record(new DisenchantOccurrence(
                        'disenchant.it.semconv.ambiguous_class.v1',
                        ['className' => $placement->className, 'matches' => count($targets)],
                    ));
                }
                continue;
            }

            foreach ($targets[0]->stmts as $statement) {
                if (!$statement instanceof Stmt\ClassConst) {
                    continue;
                }
                foreach ($statement->consts as $constant) {
                    $value = $constant->value;
                    $matches = match ($placement->type) {
                        'string' => $value instanceof Node\Scalar\String_ && $value->value === $placement->value,
                        'int' => $value instanceof Node\Scalar\Int_ && $value->value === (int) $placement->value,
                        // Detection stores floats via `(string)` (precision-limited), so compare
                        // against the same canonical string form to survive the lossy round-trip.
                        'float' => $value instanceof Node\Scalar\Float_ && (string) $value->value === $placement->value,
                        default => false,
                    };
                    if ($constant->name->toString() !== $placement->constantName || !$matches) {
                        continue;
                    }

                    $start = $value->getStartFilePos();
                    $end = $value->getEndFilePos();
                    if ($start < 0 || $end < $start) {
                        continue;
                    }
                    $edits[$start] = [$end - $start + 1, '\\' . ltrim($this->config->fullyQualifiedName(), '\\')
                        . '::' . $placement->constantName];
                    $positions[$start] = true;
                }
            }
        }

        krsort($positions);
        foreach ($positions as $start => $_) {
            $code = substr_replace($code, $edits[$start][1], $start, $edits[$start][0]);
        }

        return $code;
    }
}
