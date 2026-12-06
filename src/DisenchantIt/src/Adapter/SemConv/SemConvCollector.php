<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Adapter\SemConv;

use ItPack\DisenchantIt\Adapter\PhpIdentifierPattern;
use ItPack\DisenchantIt\Contract\SemConv\SemConvCollectorInterface;
use ItPack\DisenchantIt\Contract\SemConv\SemConvStoreInterface;
use ItPack\DisenchantIt\Exception\InvalidSemConvRegistryException;
use ItPack\DisenchantIt\Exception\SemConvCollisionException;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralKind;
use ItPack\DisenchantIt\ValueObject\Rewrite\ConstantDeclaration;
use ItPack\DisenchantIt\ValueObject\Rewrite\ConstantPlacementInterface;
use ItPack\DisenchantIt\ValueObject\Rewrite\Visibility;
use ItPack\DisenchantIt\ValueObject\SemConv\SemConvConfigInterface;
use PhpParser\Error;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\UnaryPlus;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * Builds the shared interface file's source text from a set of
 * ConstantPlacements. Read-only with respect to the original source files —
 * this only ever produces ONE new file's content; SemConvAliasRewriter
 * (below) is what touches the original classes.
 *
 * When an optional {@see SemConvStoreInterface} is supplied, collect() loads
 * the prior registry from it when no explicit $existingSource is given, and
 * persists the merged result back to it — giving stable, accumulating SemConv
 * names across runs without Core touching the filesystem.
 */
final readonly class SemConvCollector implements SemConvCollectorInterface
{
    private const int MAX_LITERAL_DEPTH = 64;

    private Parser $parser;

    public function __construct(
        private SemConvConfigInterface $config,
        private ?SemConvStoreInterface $store = null,
        ?Parser $parser = null,
    ) {
        $this->parser = $parser ?? new ParserFactory()->createForNewestSupportedVersion();
    }

    /**
     * @param list<ConstantPlacementInterface> $placements
     * @param string|null $existingSource the CURRENT content of the SemConv
     *        file, if one already exists from a prior run — passed in
     *        explicitly (rather than this class reading the filesystem
     *        itself) to keep it a pure string-in/string-out transform, the same
     *        discipline as the rest of DisenchantIt. When null and a store is
     *        wired, the existing source is loaded from the store instead.
     *        Without this, a second run whose Step 1 finds fewer NEW candidates
     *        than a first run found (expected, since idempotent Step 1 finds
     *        nothing left to promote) would regenerate an interface containing
     *        only this run's placements — silently discarding every constant a
     *        prior run had already collected. Found and fixed via an actual
     *        two-runs-in-a-row test, not by inspection.
     */
    public function collect(array $placements, ?string $existingSource = null): string
    {
        if ($existingSource === null && $this->store instanceof SemConvStoreInterface) {
            $existingSource = $this->store->load();
        }

        /** @var array<string, array{type: string, value: string}> $entries */
        $entries = $this->extractExistingEntries($existingSource);
        $collisionNames = [];

        foreach ($placements as $placement) {
            $name = $placement->constantName;
            if (!$this->isValidName($name)) {
                throw new InvalidSemConvRegistryException('Invalid SemConv registry constant.');
            }
            $canonical = $this->canonicalValue($placement);

            if (isset($entries[$name]) && ($entries[$name]['type'] !== $placement->type
                || $entries[$name]['value'] !== $canonical)) {
                if (!in_array($name, $collisionNames, true)) {
                    $collisionNames[] = $name;
                }
                continue;
            }

            $entries[$name] = [
                'type' => $placement->type,
                'value' => $canonical,
            ];
        }

        if ($collisionNames !== []) {
            throw new SemConvCollisionException($collisionNames);
        }

        ksort($entries);

        $rendered = $this->render($entries);

        // Persist the merged registry back to the store (when wired) so the
        // next run loads these entries and keeps names stable. No-op without a
        // store — the pure string transform is unchanged.
        if ($this->store instanceof SemConvStoreInterface) {
            $this->store->save($rendered);
        }

        return $rendered;
    }

    /**
     * Canonicalizes a placement's value to a var_export-style string keyed by
     * its declared type, so `0x1F` and `31` both become `'31'` and share one
     * SemConv entry (numeric) while strings stay quoted.
     */
    private function canonicalValue(ConstantPlacementInterface $placement): string
    {
        return match (LiteralKind::fromKind($placement->type)) {
            LiteralKind::Int => var_export((int) $placement->value, true),
            LiteralKind::Float => $this->renderFloat((float) $placement->value),
            LiteralKind::String => var_export($placement->value, true),
        };
    }

    /** @return array<string, array{type: string, value: string}> */
    private function extractExistingEntries(?string $existingSource): array
    {
        if ($existingSource === null) {
            return [];
        }

        try {
            $statements = $this->parser->parse($existingSource) ?? [];
        } catch (Error $error) {
            throw new InvalidSemConvRegistryException('Invalid SemConv registry source.', 0, $error);
        }

        if (isset($statements[0]) && $statements[0] instanceof Declare_) {
            $declare = $statements[0];
            array_shift($statements);
            if (
                count($declare->declares) !== 1
                || !$declare->declares[0]->value instanceof Int_
                || $declare->declares[0]->value->value !== 1
                || $declare->stmts !== null
                || $declare->declares[0]->key->toString() !== 'strict_types'
            ) {
                throw new InvalidSemConvRegistryException('Invalid SemConv registry declaration.');
            }
        }
        if ($this->config->namespace !== null) {
            if (count($statements) !== 1 || !$statements[0] instanceof Namespace_
                || $statements[0]->name?->toString() !== $this->config->namespace) {
                throw new InvalidSemConvRegistryException('Invalid SemConv registry namespace.');
            }
            $statements = $statements[0]->stmts;
        }
        if (
            count($statements) !== 1
            || !$statements[0] instanceof Interface_
            || $statements[0]->extends !== []
            || $statements[0]->attrGroups !== []
            || $statements[0]->name?->toString() !== $this->config->interfaceName
        ) {
            throw new InvalidSemConvRegistryException('Invalid SemConv registry interface.');
        }

        // Regeneration retains only its own interface docblock; reject any other comments.
        $generatedDoc = null;
        foreach (token_get_all($this->render([])) as $token) {
            if (is_array($token) && $token[0] === T_DOC_COMMENT) {
                $generatedDoc = $token[1];
                break;
            }
        }
        $seenGeneratedDoc = false;
        foreach (token_get_all($existingSource) as $token) {
            if (!is_array($token) || !in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if ($seenGeneratedDoc || $token[0] !== T_DOC_COMMENT || $token[1] !== $generatedDoc
                || $statements[0]->getDocComment()?->getText() !== $generatedDoc) {
                throw new InvalidSemConvRegistryException('Unsupported SemConv registry comment.');
            }
            $seenGeneratedDoc = true;
        }

        $entries = [];
        foreach ($statements[0]->stmts as $declaration) {
            if (
                !$declaration instanceof ClassConst
                || $declaration->attrGroups !== []
                || !$declaration->isPublic()
                || $declaration->isFinal()
                || count($declaration->consts) !== 1
            ) {
                throw new InvalidSemConvRegistryException('Invalid SemConv registry member.');
            }
            $constant = $declaration->consts[0];
            $name = $constant->name->toString();
            $type = $declaration->type instanceof Identifier ? $declaration->type->toString() : '';
            if (
                isset($entries[$name])
                || !$this->isValidName($name)
                || !in_array($type, ['string', 'int', 'float'], true)
            ) {
                throw new InvalidSemConvRegistryException('Invalid SemConv registry constant.');
            }
            $value = $this->literalValue($constant->value);
            if (
                ($type === 'string' && !is_string($value))
                || ($type === 'int' && !is_int($value))
                || (
                    $type === 'float'
                    && !is_float($value)
                    && !is_int($value)
                )
            ) {
                throw new InvalidSemConvRegistryException('Invalid SemConv registry value type.');
            }
            $entries[$name] = [
                'type' => $type,
                'value' => $type === 'float' ? $this->renderFloat((float) $value) : var_export($value, true),
            ];
        }

        return $entries;
    }

    private function isValidName(string $name): bool
    {
        return preg_match('/\A' . PhpIdentifierPattern::IDENTIFIER . '\z/D', $name) === 1
            && strcasecmp($name, 'class') !== 0;
    }

    private function literalValue(Expr $expr, int $depth = 0): string|int|float
    {
        if ($depth > self::MAX_LITERAL_DEPTH) {
            throw new InvalidSemConvRegistryException('SemConv registry expression exceeds the depth budget.');
        }
        if ($expr instanceof String_ || $expr instanceof Int_
            || $expr instanceof Float_) {
            return $expr->value;
        }
        if ($expr instanceof Concat) {
            $left = $this->literalValue($expr->left, $depth + 1);
            $right = $this->literalValue($expr->right, $depth + 1);
            if (is_string($left) && is_string($right)) {
                return $left . $right;
            }
        }
        if ($expr instanceof UnaryMinus || $expr instanceof UnaryPlus) {
            $value = $this->literalValue($expr->expr, $depth + 1);
            if (is_int($value) || is_float($value)) {
                return $expr instanceof UnaryMinus ? -$value : $value;
            }
        }
        throw new InvalidSemConvRegistryException('Unsupported SemConv registry expression.');
    }

    private function renderFloat(float $value): string
    {
        if (!is_finite($value)) {
            throw new InvalidSemConvRegistryException('Non-finite SemConv float value.');
        }
        /** @noinspection PrintfScanfArgumentsInspection */
        $rendered = sprintf('%.17h', $value);

        return !str_contains($rendered, '.') && !str_contains($rendered, 'e') && !str_contains($rendered, 'E')
            ? $rendered . '.0' : $rendered;
    }

    /**
     * @param array $entries
     * @return string
     */
    private function render(array $entries): string
    {
        $lines = [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            ...($this->config->namespace === null ? [] : ["namespace {$this->config->namespace};", '']),
            '/**',
            ' * Generated by DisenchantIt (SemConvCollector) — a shared, dependency-free',
            ' * registry of constants collected from across the codebase, modeled after',
            ' * OpenTelemetry SemConv: one canonical name+value pair per concept, referenced',
            ' * by classes rather than duplicated across them.',
            ' *',
            ' * This interface intentionally holds ONLY constants, no methods — there is no',
            ' * business logic here, only a shared vocabulary. Classes typically reference',
            ' * these indirectly, through their OWN local constant aliasing one of these',
            ' * (see SemConvAliasRewriter) — existing `self::FOO` call sites in those',
            ' * classes are unaffected by this file existing.',
            ' *',
            ' * Regenerating this file MERGES with its existing content — re-running the',
            ' * scan adds newly-found constants without discarding ones already collected',
            ' * by a previous run.',
            ' */',
            "interface {$this->config->interfaceName}",
            '{',
        ];

        foreach ($entries as $name => $entry) {
            if (!is_string($name) || !is_array($entry)) {
                continue;
            }
            $value = $entry['value'] ?? null;
            $type = $entry['type'] ?? null;
            if (!is_string($value) || !is_string($type)) {
                continue;
            }
            $lines[] = new ConstantDeclaration(
                name: $name,
                valueExpression: $value,
                typeKeyword: $type,
                visibility: Visibility::Public,
            )->toCodeLine();
        }

        $lines[] = '}';
        $lines[] = '';

        /** @phpstan-ignore-next-line */
        return implode("\n", $lines);
    }
}
