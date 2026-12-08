<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Adapter\Rewriting;

use ItPack\DisenchantIt\Adapter\PhpIdentifierPattern;
use ItPack\DisenchantIt\Contract\Rewriting\RewriterInterface;
use ItPack\DisenchantIt\Exception\AmbiguousClassNameException;
use ItPack\DisenchantIt\Exception\ConstantNameCollisionException;
use ItPack\DisenchantIt\Exception\ParseFailureException;
use ItPack\DisenchantIt\Exception\ReplacementMismatchException;
use ItPack\DisenchantIt\Exception\TypeNameCollisionException;
use ItPack\DisenchantIt\Exception\UnsafeInsertionException;
use ItPack\DisenchantIt\ValueObject\Result\PromotionArtifactInterface;
use ItPack\DisenchantIt\ValueObject\Rewrite\InsertionInterface;
use ItPack\DisenchantIt\ValueObject\Rewrite\ReplacementInterface;
use PhpParser\Error as ParserError;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpToken;

/**
 * Line-based implementation of RewriterInterface: no AST reprinting, no
 * nette/php-generator Printer, no full-file regeneration. Every line NOT
 * touched by an artifact is left byte-for-byte identical.
 *
 * Consumes a list of PromotionArtifacts — the single shape every promotion
 * target emits.
 *
 * Two operations, always in this order:
 *
 *   1. Literal-to-reference replacement, one exact line at a time, using each
 *      occurrence's recorded line number from the detector.
 *   2. Declaration insertion — consts inside the class body (after the opening
 *      brace), enums at file top level (after the class's closing brace) — from
 *      the BOTTOM of the file upward so earlier insertions don't shift the line
 *      numbers of insertions still pending.
 */
final class LineBasedRewriter implements RewriterInterface
{
    /** @var array<string, array<string, list<int>>> */
    private array $qualifiedPositions = [];

    public function __construct(private ?Parser $parser = null)
    {
    }

    /**
     * @param list<PromotionArtifactInterface> $items
     */
    public function rewrite(string $code, array $items, bool $dryRun = false): string
    {
        if ($items === []) {
            return $code;
        }

        $this->qualifiedPositions = [];

        $lines = explode("\n", $code);
        $originalLines = $lines;

        // --- Step 1: literal -> reference ---

        // Single-line edits are in-place (no line shift); multi-line edits (e.g.
        // heredoc bodies) replace a span of lines and therefore change the line
        // count. Process every replacement ordered by start line, tracking a
        // running delta so later edits still land on the correct line.
        $replacements = [];
        foreach ($items as $artifact) {
            foreach ($artifact->replacements as $replacement) {
                $replacements[] = $replacement;
            }
        }

        // Order by start line, then by column descending within a line: editing
        // a later token first leaves earlier columns on the same line untouched,
        // so each recorded column still points at its own token. Replacements
        // without a column sort last and fall back to a substring search.
        usort($replacements, static function ($a, $b): int {
            $byLine = $a->line <=> $b->line;
            if ($byLine !== 0) {
                return $byLine;
            }

            return ($b->column ?? -1) <=> ($a->column ?? -1);
        });

        // A multi-line span shifts every LATER line, but not the remainder of
        // its own start line: the span's first line keeps the prefix that
        // precedes the heredoc, so single-line edits sharing that start line
        // still address the original index. Hold each span's line-count change
        // back (pendingDelta) until processing moves to a later start line.
        $delta = 0;
        $pendingDelta = 0;
        $currentLine = null;
        $columnShifts = [];
        foreach ($replacements as $replacement) {
            if ($replacement->line !== $currentLine) {
                $delta += $pendingDelta;
                $pendingDelta = 0;
                $currentLine = $replacement->line;
            }

            $index = $replacement->line - 1 - $delta; // token lines are 1-based

            $isSpan = $replacement->endLine !== null && $replacement->endLine > $replacement->line;

            if ($isSpan) {
                $endIndex = $replacement->endLine - 1 - $delta;

                if (!isset($lines[$index]) || !isset($lines[$endIndex])) {
                    throw new ReplacementMismatchException($replacement->line);
                }

                /** @phpstan-ignore-next-line */
                $span = implode("\n", array_slice($lines, $index, $endIndex - $index + 1));
                $pos = $this->replacementPosition($span, $replacement, $columnShifts[$replacement->line] ?? 0);
                if ($pos === false) {
                    throw new ReplacementMismatchException($replacement->line);
                }
                $newSpan = substr_replace($span, $replacement->replacement, $pos, strlen($replacement->needle));

                // Preserve original closing-line columns for later suffix replacements.
                $oldPrefixLength = $pos + strlen($replacement->needle);
                $newPrefix = substr($span, 0, $pos) . $replacement->replacement;
                $endLineStart = strrpos($span, "\n");
                if ($endLineStart !== false && $oldPrefixLength > $endLineStart) {
                    $oldLastLine = $oldPrefixLength - $endLineStart - 1;
                    $newLastBreak = strrpos($newPrefix, "\n");
                    $newLastLine = strlen($newPrefix) - ($newLastBreak === false ? 0 : $newLastBreak + 1);
                    $columnShifts[$replacement->endLine] = $newLastLine - $oldLastLine;
                }

                $newLines = explode("\n", $newSpan);
                $removed = $endIndex - $index + 1;
                array_splice($lines, $index, $removed, $newLines);
                $pendingDelta += $removed - count($newLines);

                continue;
            }

            if (!isset($lines[$index])) {
                throw new ReplacementMismatchException($replacement->line);
            }

            $pos = $this->replacementPosition($lines[$index], $replacement, $columnShifts[$replacement->line] ?? 0);
            if ($pos !== false) {
                $lines[$index] = substr_replace(
                    $lines[$index],
                    $replacement->replacement,
                    $pos,
                    strlen($replacement->needle),
                );
            }
        }

        // --- Step 2: insert declarations, bottom-of-file first ---

        $insertionPoints = $this->planInsertions($lines, $items, $originalLines);

        if ($dryRun) {
            return $code;
        }

        krsort($insertionPoints);

        foreach ($insertionPoints as $afterLineIndex => $declarationLines) {
            array_splice($lines, $afterLineIndex + 1, 0, $declarationLines);
        }

        /** @phpstan-ignore-next-line */
        return implode("\n", $lines);
    }

    /**
     * @param list<string> $lines
     * @param list<PromotionArtifactInterface> $artifacts
     * @param list<string> $originalLines
     * @return array<int, list<string>> line-index => lines to insert after it
     */
    private function planInsertions(array $lines, array $artifacts, array $originalLines): array
    {
        /** @var array<string, list<InsertionInterface>> $insertionsByClass */
        $insertionsByClass = [];
        foreach ($artifacts as $artifact) {
            foreach ($artifact->insertions as $insertion) {
                $key = ($insertion->topLevel ? 'top:' : 'body:') . $insertion->className;
                $insertionsByClass[$key][] = $insertion;
            }
        }

        $insertionPoints = [];

        $typeNames = $this->existingTypeNames($originalLines);
        $importedNames = null;
        foreach ($insertionsByClass as $classInsertions) {
            $className = $classInsertions[0]->className;
            if (!str_starts_with($className, '\\') && ($typeNames[strtolower($className)] ?? 0) > 1) {
                throw new AmbiguousClassNameException($className);
            }
            if ($classInsertions[0]->topLevel) {
                $braces = $this->findClassBodyBraces($lines, $className);
                if ($braces === null || $braces['closing'] === null) {
                    if (str_starts_with($className, '\\')) {
                        throw new UnsafeInsertionException($className);
                    }
                    continue; // class not found in this file — not this file's insertion to apply
                }
                $importedNames ??= $this->importedTypeNames($originalLines);

                foreach ($classInsertions as $insertion) {
                    $tokens = PhpToken::tokenize("<?php\n" . implode("\n", $insertion->lines));
                    foreach ($tokens as $index => $token) {
                        if ($token->id !== T_ENUM) {
                            continue;
                        }
                        do {
                            ++$index;
                        } while (isset($tokens[$index]) && $tokens[$index]->isIgnorable());
                        if (!isset($tokens[$index]) || $tokens[$index]->id !== T_STRING) {
                            continue;
                        }
                        $name = strtolower($tokens[$index]->text);
                        if (isset($typeNames[$name]) || isset($importedNames[$name])) {
                            throw new TypeNameCollisionException($tokens[$index]->text);
                        }
                        $typeNames[$name] = 1;
                    }
                }

                $declarationLines = $this->flattenLines($classInsertions);
                if ($declarationLines === []) {
                    continue;
                }

                if (!$braces['safeClosing']) {
                    throw new UnsafeInsertionException($className);
                }
                $anchorIndex = $braces['closing'];
                $insertionPoints[$anchorIndex] = array_merge($insertionPoints[$anchorIndex] ?? [], $declarationLines);

                continue;
            }

            // Class-body insertion: consts go right after the opening brace.
            $braceLineIndex = $this->findClassOpeningBraceLine($lines, $className);
            if ($braceLineIndex === null) {
                if (str_starts_with($className, '\\')) {
                    throw new UnsafeInsertionException($className);
                }
                continue;
            }

            $existingConstants = $this->findExistingConstants($originalLines, $className);

            $declarationLines = [];
            $plannedConstants = [];
            foreach ($classInsertions as $insertion) {
                foreach ($insertion->lines as $lineText) {
                    $constName = $this->constantNameFromLine($lineText);
                    if ($constName !== null && isset($plannedConstants[$constName])) {
                        if ($plannedConstants[$constName] !== $lineText) {
                            throw new ConstantNameCollisionException($className, $constName);
                        }

                        continue;
                    }
                    if ($constName !== null) {
                        $plannedConstants[$constName] = $lineText;
                    }
                    if ($constName !== null && array_key_exists($constName, $existingConstants)) {
                        if ($existingConstants[$constName] === null
                            || $existingConstants[$constName] !== $this->scalarConstantSignature($lineText)) {
                            throw new ConstantNameCollisionException($className, $constName);
                        }

                        continue;
                    }
                    $declarationLines[] = $lineText;
                }
            }

            if ($declarationLines === []) {
                continue;
            }

            $braces = $this->findClassBodyBraces($lines, $className);
            if ($braces === null || $braces['closing'] === null
                || $braces['closing'] === $braceLineIndex || !$braces['safeOpening']) {
                throw new UnsafeInsertionException($className);
            }

            $insertionPoints[$braceLineIndex] = array_merge($insertionPoints[$braceLineIndex] ?? [], $declarationLines);
        }

        return $insertionPoints;
    }

    /**
     * @param list<InsertionInterface> $insertions
     * @return list<string>
     */
    private function flattenLines(array $insertions): array
    {
        $lines = [];
        foreach ($insertions as $insertion) {
            foreach ($insertion->lines as $lineText) {
                $lines[] = $lineText;
            }
        }

        return $lines;
    }

    /**
     * @param list<string> $lines
     * @return array<string, int>
     */
    private function existingTypeNames(array $lines): array
    {
        $names = [];
        $tokens = PhpToken::tokenize(implode("\n", $lines));
        foreach ($tokens as $index => $token) {
            if (!in_array($token->id, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                continue;
            }
            do {
                ++$index;
            } while (isset($tokens[$index]) && $tokens[$index]->isIgnorable());
            if (isset($tokens[$index]) && $tokens[$index]->id === T_STRING) {
                $name = strtolower($tokens[$index]->text);
                $names[$name] = ($names[$name] ?? 0) + 1;
            }
        }

        return $names;
    }

    /**
     * Imports are checked across the whole file, conservatively including other
     * namespace blocks, because insertion anchors only carry short class names.
     *
     * @param list<string> $lines
     * @return array<string, true>
     */
    private function importedTypeNames(array $lines): array
    {
        $this->parser ??= new ParserFactory()->createForNewestSupportedVersion();
        try {
            $statements = $this->parser->parse(implode("\n", $lines)) ?? [];
        } catch (ParserError $parserError) {
            throw new ParseFailureException($parserError->getCode(), $parserError);
        }
        $names = [];
        foreach ($statements as $statement) {
            $scope = $statement instanceof Namespace_ ? $statement->stmts : [$statement];
            foreach ($scope as $import) {
                if (!$import instanceof Use_ && !$import instanceof GroupUse) {
                    continue;
                }
                foreach ($import->uses as $use) {
                    $type = $use->type === Use_::TYPE_UNKNOWN ? $import->type : $use->type;
                    if ($type === Use_::TYPE_NORMAL) {
                        $names[strtolower($use->getAlias()->toString())] = true;
                    }
                }
            }
        }

        return $names;
    }

    /**
     * @param list<string> $lines
     * @return array<string, string|null> A null signature is deliberately not reusable.
     */
    private function findExistingConstants(array $lines, string $className): array
    {
        $position = $this->qualifiedNamePosition($lines, $className);
        if (str_starts_with($className, '\\') && $position === null) {
            return [];
        }
        $shortName = substr($className, (int) strrpos('\\' . $className, '\\'));
        $tokens = PhpToken::tokenize(implode("\n", $lines));
        $count = count($tokens);
        foreach ($tokens as $i => $iValue) {
            if (!in_array($iValue->id, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                continue;
            }
            $j = $i + 1;
            while ($j < $count && $tokens[$j]->isIgnorable()) {
                ++$j;
            }
            if ($j >= $count || $tokens[$j]->id !== T_STRING || $tokens[$j]->text !== $shortName
                || ($position !== null && $tokens[$j]->pos !== $position)) {
                continue;
            }
            while ($j < $count && $tokens[$j]->text !== '{') {
                ++$j;
            }
            $depth = 1;
            $constants = [];
            for (++$j; $j < $count && $depth > 0; ++$j) {
                $token = $tokens[$j];
                // Only structural braces and interpolation openers affect depth.
                // A `{`/`}` that is string content (T_ENCAPSED_AND_WHITESPACE,
                // e.g. the literal `}` in `"{x$name}"`) must be ignored, and the
                // `${` / `{$` openers (T_DOLLAR_OPEN_CURLY_BRACES / T_CURLY_OPEN)
                // must be counted so their matching `}` stays balanced.
                $isStringContent = $token->id === T_ENCAPSED_AND_WHITESPACE;
                if (!$isStringContent && ($token->text === '{' || $token->id === T_DOLLAR_OPEN_CURLY_BRACES)) {
                    ++$depth;
                } elseif (!$isStringContent && $token->text === '}') {
                    --$depth;
                } elseif ($depth === 1 && $token->id === T_CONST) {
                    $declaration = '';
                    $names = [];
                    $lastName = null;
                    $nesting = 0;
                    do {
                        $part = $tokens[$j];
                        $declaration .= $part->text;
                        if ($part->isIgnorable()) {
                            // whitespace / comments never form the name
                        } elseif ($part->text === '=' && $nesting === 0 && $lastName !== null) {
                            $names[] = $lastName;
                        } elseif (in_array($part->text, ['(', '[', '{'], true)) {
                            ++$nesting;
                        } elseif (in_array($part->text, [')', ']', '}'], true)) {
                            --$nesting;
                        } elseif ($nesting === 0) {
                            // The name is the token immediately before `=`; it
                            // may be a keyword token (e.g. T_MATCH), not only
                            // T_STRING, so accept any non-ignorable token here.
                            $lastName = $part->text;
                        }
                        ++$j;
                    } while ($j < $count && ($part->text !== ';' || $nesting !== 0));
                    --$j;
                    $signature = count($names) === 1 ? $this->scalarConstantSignature($declaration) : null;
                    foreach ($names as $name) {
                        $constants[$name] = $signature;
                    }
                }
            }

            return $constants;
        }

        return [];
    }

    /**
     * Locates the needle within a single line. When the replacement carries a
     * recorded column it must match exactly, so a repeated substring elsewhere
     * is not rewritten by mistake. Without a column, use the first match.
     */
    private function replacementPosition(string $line, ReplacementInterface $replacement, int $columnShift): int|false
    {
        $column = $replacement->column;
        $length = strlen($replacement->needle);
        if ($column !== null) {
            $column += $columnShift;
            if ($column < 0 || $column + $length > strlen($line)
                || substr($line, $column, $length) !== $replacement->needle) {
                throw new ReplacementMismatchException($replacement->line);
            }

            return $column;
        }

        return strpos($line, $replacement->needle);
    }

    private function scalarConstantSignature(string $declaration): ?string
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize('<?php ' . $declaration),
            static fn (PhpToken $token): bool => !$token->isIgnorable() && $token->id !== T_OPEN_TAG,
        ));
        $const = null;
        foreach ($tokens as $index => $token) {
            if ($token->id === T_CONST) {
                $const = $index;
                break;
            }
        }
        if ($const === null) {
            return null;
        }
        $tokens = array_slice($tokens, $const);
        $equals = array_find_key($tokens, static fn (PhpToken $token): bool => $token->text === '=');
        if ($equals === null) {
            return null;
        }
        if (array_last($tokens)->text !== ';') {
            return null;
        }
        $value = array_slice($tokens, $equals + 1, -1);
        $scalarIndex = count($value) === 2 && in_array($value[0]->text, ['+', '-'], true) ? 1 : 0;
        if (count($value) !== $scalarIndex + 1 || !isset($value[$scalarIndex])
            || !in_array($value[$scalarIndex]->id, [T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_DNUMBER], true)) {
            return null;
        }

        return implode('|', array_map(static fn (PhpToken $token): string => $token->id . ':' . $token->text, $tokens));
    }

    /**
     * Extracts the constant name from a `const [type] NAME =` declaration
     * line, or null when the line is not a const declaration. Single source
     * of truth for both the duplicate guard in planInsertions() and the
     * planned insertion collision checks.
     */
    private function constantNameFromLine(string $line): ?string
    {
        /** @phpstan-ignore-next-line */
        if (preg_match('/\bconst\s+(?:' . PhpIdentifierPattern::IDENTIFIER . '\s+)?('
            . PhpIdentifierPattern::IDENTIFIER . ')\s*=/', $line, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /**
     * Finds the actual declaration and its structural braces, ignoring text in
     * comments and strings while accounting for interpolated-string braces.
     *
     * @param list<string> $lines
     * @return array{opening: int|null, closing: int|null, safeOpening: bool, safeClosing: bool}|null null when no
     *         declaration with that name exists in this file
     */
    private function findClassBodyBraces(array $lines, string $className): ?array
    {
        $position = $this->qualifiedNamePosition($lines, $className);
        if (str_starts_with($className, '\\') && $position === null) {
            return null;
        }
        $shortName = substr($className, (int) strrpos('\\' . $className, '\\'));
        $code = implode("\n", $lines);
        $tokens = PhpToken::tokenize($code);
        $count = count($tokens);
        foreach ($tokens as $index => $token) {
            if (!in_array($token->id, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                continue;
            }
            do {
                ++$index;
            } while (isset($tokens[$index]) && $tokens[$index]->isIgnorable());
            if (!isset($tokens[$index]) || $tokens[$index]->id !== T_STRING
                || $tokens[$index]->text !== $shortName
                || ($position !== null && $tokens[$index]->pos !== $position)) {
                continue;
            }
            $opening = null;
            $safeOpening = false;
            $depth = 0;
            for (; $index < $count; ++$index) {
                $part = $tokens[$index];
                if ($part->id === ord('{') || $part->id === T_CURLY_OPEN
                    || $part->id === T_DOLLAR_OPEN_CURLY_BRACES) {
                    if ($opening === null) {
                        $opening = $part->line - 1;
                        if ($part->pos >= 0) {
                            $lineEnd = strpos($code, "\n", $part->pos);
                            $suffixLength = $lineEnd === false ? null : $lineEnd - $part->pos - 1;
                            $suffix = substr($code, $part->pos + 1, $suffixLength);
                            $safeOpening = $suffix !== false && trim($suffix) === '';
                        }
                    }
                    ++$depth;
                } elseif ($part->id === ord('}') && $opening !== null) {
                    --$depth;
                    if ($depth === 0) {
                        $safeClosing = false;
                        if ($part->pos >= 0) {
                            $lineEnd = strpos($code, "\n", $part->pos);
                            $suffixLength = $lineEnd === false ? null : $lineEnd - $part->pos - 1;
                            $suffix = substr($code, $part->pos + 1, $suffixLength);
                            $safeClosing = $suffix !== false && trim($suffix) === '';
                        }

                        return ['opening' => $opening, 'closing' => $part->line - 1,
                            'safeOpening' => $safeOpening, 'safeClosing' => $safeClosing];
                    }
                }
            }

            return ['opening' => $opening, 'closing' => null, 'safeOpening' => $safeOpening, 'safeClosing' => false];
        }

        return null;
    }

    /**
     * Finds the line index of the `{` that opens the given class/enum body.
     *
     * @param list<string> $lines
     */
    private function findClassOpeningBraceLine(array $lines, string $className): ?int
    {
        $braces = $this->findClassBodyBraces($lines, $className);

        return $braces === null ? null : $braces['opening'];
    }

    /** @param list<string> $lines */
    private function qualifiedNamePosition(array $lines, string $className): ?int
    {
        if (!str_starts_with($className, '\\')) {
            return null;
        }

        $code = implode("\n", $lines);
        $key = hash('sha256', $code);
        if (!isset($this->qualifiedPositions[$key])) {
            $this->parser ??= new ParserFactory()->createForNewestSupportedVersion();
            try {
                $statements = $this->parser->parse($code) ?? [];
            } catch (ParserError $error) {
                throw new ParseFailureException($error->getCode(), $error);
            }
            $traverser = new NodeTraverser();
            $traverser->addVisitor(new NameResolver());
            $statements = $traverser->traverse($statements);
            $positions = [];
            foreach (new NodeFinder()->findInstanceOf($statements, ClassLike::class) as $type) {
                if ($type->name !== null && $type->namespacedName !== null) {
                    $positions[strtolower($type->namespacedName->toString())][] = $type->name->getStartFilePos();
                }
            }
            $this->qualifiedPositions[$key] = $positions;
        }
        $matches = $this->qualifiedPositions[$key][strtolower(ltrim($className, '\\'))] ?? [];
        if (count($matches) > 1 || ($matches !== [] && $matches[0] < 0)) {
            throw new AmbiguousClassNameException($className);
        }

        return $matches[0] ?? null;
    }
}
