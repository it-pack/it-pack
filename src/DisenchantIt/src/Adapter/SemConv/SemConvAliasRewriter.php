<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Adapter\SemConv;

use ItPack\DisenchantIt\Contract\Reporting\ExecutionRecorderInterface;
use ItPack\DisenchantIt\Contract\SemConv\SemConvAliasRewriterInterface;
use ItPack\DisenchantIt\ValueObject\Execution\DisenchantOccurrence;
use ItPack\DisenchantIt\ValueObject\Rewrite\ConstantPlacementInterface;
use ItPack\DisenchantIt\ValueObject\SemConv\SemConvConfigInterface;
use PhpParser\Error;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;

/** Replaces only proven matching class-constant literal expressions. */
final readonly class SemConvAliasRewriter implements SemConvAliasRewriterInterface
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

        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver());

        $statements = $traverser->traverse($statements);
        $classes = [];
        $qualifiedClasses = [];
        foreach (new NodeFinder()->findInstanceOf($statements, ClassLike::class) as $node) {
            if ($node->name !== null) {
                $classes[strtolower($node->name->toString())][] = $node;
                if ($node->namespacedName !== null) {
                    $qualifiedClasses[strtolower($node->namespacedName->toString())][] = $node;
                }
            }
        }

        /** @var array<int, array{int, string}> $edits */
        $edits = [];
        $positions = [];
        foreach ($placements as $placement) {
            $targets = str_starts_with($placement->className, '\\')
                ? ($qualifiedClasses[strtolower(ltrim($placement->className, '\\'))] ?? [])
                : ($classes[strtolower($placement->className)] ?? []);
            if (count($targets) !== 1) {
                if (count($targets) > 1 && $recorder instanceof ExecutionRecorderInterface) {
                    $recorder->record(new DisenchantOccurrence(
                        'disenchant.it.semconv.ambiguous_class.v1',
                        ['className' => $placement->className, 'matches' => count($targets)],
                    ));
                }
                continue;
            }

            foreach ($targets[0]->stmts as $statement) {
                if (!$statement instanceof ClassConst) {
                    continue;
                }
                foreach ($statement->consts as $constant) {
                    $value = $constant->value;
                    $matches = match ($placement->type) {
                        'string' => $value instanceof String_ && $value->value === $placement->value,
                        'int' => $value instanceof Int_ && $value->value === (int) $placement->value,
                        'float' => $value instanceof Float_ && $value->value === (float) $placement->value,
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
