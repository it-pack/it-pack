<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Adapter\Detection;

use ItPack\DisenchantIt\Contract\Detection\ContentClassifierInterface;
use ItPack\DisenchantIt\Contract\Detection\MagicLiteralVisitorInterface;
use ItPack\DisenchantIt\Contract\Detection\NamingContextExtractorInterface;
use ItPack\DisenchantIt\Contract\Detection\RoleClassifierInterface;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralInterface;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralKind;
use ItPack\DisenchantIt\ValueObject\Literal\NumberLiteral;
use ItPack\DisenchantIt\ValueObject\Literal\StringLiteral;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScopeInterface;
use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp\BitwiseAnd;
use PhpParser\Node\Expr\BinaryOp\BitwiseOr;
use PhpParser\Node\Expr\BinaryOp\BitwiseXor;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\DNumber;
use PhpParser\Node\Scalar\LNumber;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

/**
 * Collects every literal (String_, LNumber, DNumber) in every method of every
 * class in a file, tagging each with its classified role and recording its
 * EXACT raw source token (e.g. `1_000_000`, `0x1F`) alongside the parsed
 * scalar value.
 *
 * Deliberately does not decide what to DO with a candidate — that's a
 * filtering/strategy concern layered on top of this raw collection, not this
 * visitor's job (keep detection and policy separate).
 */
final class MagicLiteralVisitor extends NodeVisitorAbstract implements MagicLiteralVisitorInterface
{
    /** @var list<LiteralInterface> */
    private array $found = [];

    private ?string $currentClass = null;

    private ?string $currentMethod = null;

    private string $namespace = '';

    /** @var array<int, array{?string, ?string}> */
    private array $classStack = [];

    /** @var list<int>|null */
    private ?array $lineStarts = null;

    private int $lineCursor = 0;

    public function __construct(
        private readonly RoleClassifierInterface $classifier,
        private readonly NamingContextExtractorInterface $extractor,
        private readonly string $code,
        private readonly ContentClassifierInterface $contentClassifier,
        private readonly int $maxHeredocBodyChars = DisenchantScopeInterface::DEFAULT_MAX_HEREDOC_BODY_CHARS,
    ) {
    }

    /**
     * Anonymous class bodies are skipped because they have no stable name for
     * the downstream insertion and alias contracts.
     */
    public function enterNode(Node $node): null|int
    {
        if ($node instanceof Namespace_) {
            $this->namespace = $node->name?->toString() ?? '';
        }

        if ($node instanceof ClassLike) {
            if (!$node->name instanceof Identifier) {
                return NodeTraverser::DONT_TRAVERSE_CHILDREN;
            }
            $this->classStack[] = [$this->currentClass, $this->currentMethod];
            $this->currentClass = '\\' . ($this->namespace === '' ? '' : $this->namespace . '\\')
                . $node->name->toString();
            $this->currentMethod = null;
        }

        if ($node instanceof ClassMethod) {
            $this->currentMethod = $node->name->toString();
        }

        if ($node instanceof EnumCase) {
            $this->currentMethod = 'case ' . $node->name->toString();
        }

        if ($node instanceof String_) {
            /** @phpstan-ignore-next-line */
            $nodeKind = $node->getAttribute('kind');

            // Heredoc / nowdoc bodies: collect the body as one string literal
            // (size-gated), leave interpolated strings for a later phase.
            if ($nodeKind === String_::KIND_HEREDOC || $nodeKind === String_::KIND_NOWDOC) {
                if ($this->isInsideClassConstDeclaration($node)) {
                    return null; // a constant's own declared value — not a usage site
                }

                $body = $node->value;

                // Size-gated: skip empty or oversized bodies (bounded cost for
                // the opt-in string-coverage scan; the limit comes from
                // DisenchantScope). Heredocs without interpolation parse as a
                // plain `String_`, so `$node->value` already holds the full body.
                if ($body === '' || ($this->maxHeredocBodyChars > 0 && strlen($body) > $this->maxHeredocBodyChars)) {
                    return null;
                }

                /** @phpstan-ignore-next-line */
                $parent = $node->getAttribute('parent');
                $typedParent = $parent instanceof Node ? $parent : null;
                $role = $this->classifier->classify($node, $typedParent);

                $proto = new StringLiteral(
                    value: $body,
                    line: $node->getStartLine(),
                    role: $role,
                    className: $this->currentClass ?? '(unknown)',
                    methodName: $this->currentMethod ?? '(unknown)',
                    raw: $this->rawOf($node),
                    endLine: $node->getEndLine(),
                    column: $this->columnOf($node),
                );

                $this->found[] = new StringLiteral(
                    value: $proto->value,
                    line: $proto->line,
                    role: $proto->role,
                    className: $proto->className,
                    methodName: $proto->methodName,
                    raw: $proto->raw,
                    namingContext: $this->extractor->extract($node, $node->getStartLine(), $this->code),
                    subkind: $this->contentClassifier->classify($proto, false),
                    endLine: $proto->endLine,
                    isClassnameString: $this->contentClassifier->isClassNameString($proto->value),
                    column: $proto->column,
                );

                return null;
            }

            if ($this->isInsideClassConstDeclaration($node)) {
                return null; // this literal IS a constant's value — not a usage site
            }

            $parent = $node->getAttribute('parent');
            $typedParent = $parent instanceof Node ? $parent : null;
            $inBitwiseContext = $typedParent instanceof BitwiseOr
                || $typedParent instanceof BitwiseAnd
                || $typedParent instanceof BitwiseXor;
            $role = $this->classifier->classify($node, $typedParent);

            $proto = new StringLiteral(
                value: $node->value,
                line: $node->getStartLine(),
                role: $role,
                className: $this->currentClass ?? '(unknown)',
                methodName: $this->currentMethod ?? '(unknown)',
                raw: $this->rawOf($node),
                endLine: $node->getEndLine(),
                column: $this->columnOf($node),
            );

            $this->found[] = new StringLiteral(
                value: $proto->value,
                line: $proto->line,
                role: $proto->role,
                className: $proto->className,
                methodName: $proto->methodName,
                raw: $proto->raw,
                namingContext: $this->extractor->extract($node, $node->getStartLine(), $this->code),
                subkind: $this->contentClassifier->classify($proto, $inBitwiseContext),
                endLine: $proto->endLine,
                isClassnameString: $this->contentClassifier->isClassNameString($proto->value),
                column: $proto->column,
            );

            return null;
        }

        if ($node instanceof LNumber || $node instanceof DNumber) {
            if ($this->isInsideClassConstDeclaration($node)) {
                return null; // a numeric constant's OWN declared value — not a usage site
            }

            /** @phpstan-ignore-next-line */
            $parent = $node->getAttribute('parent');
            $typedParent = $parent instanceof Node ? $parent : null;
            $inBitwiseContext = $typedParent instanceof BitwiseOr
                || $typedParent instanceof BitwiseAnd
                || $typedParent instanceof BitwiseXor;
            $role = $this->classifier->classify($node, $typedParent);

            /** @noinspection PrintfScanfArgumentsInspection */
            $proto = new NumberLiteral(
                kind: $node instanceof LNumber ? LiteralKind::Int->value : LiteralKind::Float->value,
                value: $node instanceof DNumber ? sprintf('%.17h', $node->value) : (string) $node->value,
                raw: $this->rawOf($node),
                line: $node->getStartLine(),
                role: $role,
                className: $this->currentClass ?? '(unknown)',
                methodName: $this->currentMethod ?? '(unknown)',
                namingContext: $this->extractor->extract($node, $node->getStartLine(), $this->code),
                endLine: $node->getEndLine(),
                column: $this->columnOf($node),
            );

            $this->found[] = new NumberLiteral(
                kind: $proto->kind,
                value: $proto->value,
                raw: $proto->raw,
                line: $proto->line,
                role: $proto->role,
                className: $proto->className,
                methodName: $proto->methodName,
                namingContext: $proto->namingContext,
                subkind: $this->contentClassifier->classify($proto, $inBitwiseContext),
                endLine: $proto->endLine,
                column: $proto->column,
            );

            return null;
        }

        return null;
    }

    public function leaveNode(Node $node): null
    {
        if ($node instanceof ClassLike && $node->name instanceof Identifier) {
            $key = array_key_last($this->classStack);
            if ($key !== null) {
                $context = $this->classStack[$key];
                unset($this->classStack[$key]);
                [$this->currentClass, $this->currentMethod] = $context;
            }
        } elseif ($node instanceof Namespace_) {
            $this->namespace = '';
        } elseif ($node instanceof ClassMethod || $node instanceof EnumCase) {
            $this->currentMethod = null;
        }

        return null;
    }

    /**
     * @return list<LiteralInterface>
     */
    public function getFound(): array
    {
        return $this->found;
    }

    /**
     * Recovers the exact source token for a node from its file offsets against
     * the original code, so `0x1F` stays `0x1F` (not `31`) and `1_000_000`
     * stays `1_000_000`.
     */
    private function rawOf(Node $node): string
    {
        $start = $node->getStartFilePos();
        $end = $node->getEndFilePos();

        if ($start < 0 || $end < $start) {
            if ($node instanceof String_ || $node instanceof LNumber || $node instanceof DNumber) {
                return (string) ($node->value ?? '');
            }

            return '';
        }

        /** @phpstan-ignore-next-line */
        return substr($this->code, $start, $end - $start + 1);
    }

    /**
     * Zero-based byte column of the node's first character within its start
     * line, so the rewriter can replace the exact recorded token rather than
     * the first matching substring on the line. Returns null when the position
     * is unavailable.
     */
    private function columnOf(Node $node): ?int
    {
        $start = $node->getStartFilePos();
        if ($start < 0 || $start > strlen($this->code)) {
            return null;
        }

        return $start - $this->lineStartOffset($start);
    }

    /**
     * Largest line-start file offset that is <= $start (0 on the first line).
     * Line starts are computed once and reused, so each column is derived by
     * subtraction against the applicable line start instead of re-scanning the
     * whole source prefix for every literal. Nodes are visited in source order,
     * so the applicable line start only moves forward and a cursor keeps the
     * lookup O(1) amortized.
     */
    private function lineStartOffset(int $start): int
    {
        if ($this->lineStarts === null) {
            $this->lineStarts = [0];
            $offset = 0;
            while (($newline = strpos($this->code, "\n", $offset)) !== false) {
                $offset = $newline + 1;
                $this->lineStarts[] = $offset;
            }
        }

        $count = count($this->lineStarts);
        while ($this->lineCursor + 1 < $count && $this->lineStarts[$this->lineCursor + 1] <= $start) {
            ++$this->lineCursor;
        }

        return $this->lineStarts[$this->lineCursor];
    }

    /**
     * Walks up from a node to see whether it sits inside a
     * `Node\Stmt\ClassConst` — i.e., IS a constant's declared value, such as
     * `private const string FOO = 'bar';` or `private const int MASK = 0x1F;`.
     * Detecting these as fresh candidates is what made earlier runs re-wrap
     * their own generated constants on every later pass, producing duplicate
     * declarations and self-referential values. A constant declaration's own
     * value must never be treated as a usage site.
     */
    private function isInsideClassConstDeclaration(Node $node): bool
    {
        /** @phpstan-ignore-next-line */
        $current = $node->getAttribute('parent');

        while ($current !== null) {
            if ($current instanceof ClassConst) {
                return true;
            }

            /** @phpstan-ignore-next-line */
            $current = $current instanceof Node
                ? $current->getAttribute('parent')
                : null;
        }

        return false;
    }
}
