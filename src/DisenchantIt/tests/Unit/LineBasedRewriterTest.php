<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\Rewriting\LineBasedRewriter;
use ItPack\DisenchantIt\Exception\AmbiguousClassNameException;
use ItPack\DisenchantIt\Exception\ConstantNameCollisionException;
use ItPack\DisenchantIt\Exception\ParseFailureException;
use ItPack\DisenchantIt\Exception\ReplacementMismatchException;
use ItPack\DisenchantIt\Exception\TypeNameCollisionException;
use ItPack\DisenchantIt\Exception\UnsafeInsertionException;
use ItPack\DisenchantIt\ValueObject\Result\PromotionArtifact;
use ItPack\DisenchantIt\ValueObject\Rewrite\Insertion;
use ItPack\DisenchantIt\ValueObject\Rewrite\Replacement;
use ItPack\DisenchantIt\ValueObject\Rewrite\TargetKind;
use PhpParser\Error as ParserError;
use PhpParser\Parser;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(LineBasedRewriter::class)]
final class LineBasedRewriterTest extends Unit
{
    private function artifact(array $insertions = [], array $replacements = []): PromotionArtifact
    {
        return new PromotionArtifact($insertions, $replacements, TargetKind::Const);
    }

    public function testEmptyItemsReturnsCodeUnchanged(): void
    {
        $code = "<?php\nclass C\n{\n}";
        $this->assertSame($code, new LineBasedRewriter()->rewrite($code, []));
    }

    public function testDryRunReturnsCodeUnchanged(): void
    {
        // The replacement and insertion would both change the source outside dry-run.
        $code = "<?php\nclass C\n{\n    public function f(): void\n    {\n        \$x = 'admin';\n    }\n}";
        $artifact = $this->artifact(
            [new Insertion('C', ["    private const string FOO = 'admin';"])],
            [new Replacement(6, "'admin'", 'self::FOO')],
        );

        $this->assertSame($code, new LineBasedRewriter()->rewrite($code, [$artifact], true));
    }

    public function testSingleLineReplacement(): void
    {
        $code = "<?php\nclass C\n{\n    public function f(): void\n    {\n        \$x = 'admin';\n    }\n}";
        $artifact = $this->artifact(
            [],
            [new Replacement(6, "'admin'", 'self::FOO')],
        );

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);

        $this->assertStringContainsString('$x = self::FOO;', $result);
        $this->assertStringNotContainsString("'admin'", $result);
    }

    public function testSingleLineReplacementNeedleNotFoundIsSkipped(): void
    {
        $code = "<?php\nclass C\n{\n    public function f(): void\n    {\n        \$x = 'admin';\n    }\n}";
        $artifact = $this->artifact(
            [],
            [new Replacement(7, "'absent'", 'self::FOO')],
        );

        $this->assertSame($code, new LineBasedRewriter()->rewrite($code, [$artifact]));
    }

    /** @dataProvider dryRunModes */
    public function testStaleSingleLineIsRejected(bool $dryRun): void
    {
        $code = "<?php\nclass C\n{\n}";
        $artifact = $this->artifact(
            [],
            [new Replacement(999, "'x'", 'self::FOO')],
        );

        $this->expectException(ReplacementMismatchException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact], $dryRun);
    }

    public function testMultiLineSpanReplacement(): void
    {
        $code = "<?php\nclass C\n{\n    public function f(): void\n    {\n        // start\n"
            . "        \$x = 'aaa'\n        . 'bbb';\n        // end\n    }\n}";
        $artifact = $this->artifact(
            [],
            [new Replacement(7, "'aaa'", 'self::FOO', 8)],
        );

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);

        $this->assertStringContainsString('$x = self::FOO', $result);
        $this->assertStringContainsString(". 'bbb';", $result);
        $this->assertStringNotContainsString("'aaa'", $result);
    }

    /** @dataProvider dryRunModes */
    public function testMultiLineSpanNeedleNotFoundIsRejected(bool $dryRun): void
    {
        $code = "<?php\nclass C\n{\n    public function f(): void\n    {\n        // start\n"
            . "        \$x = 'aaa'\n        . 'bbb';\n        // end\n    }\n}";
        $artifact = $this->artifact(
            [],
            [new Replacement(7, "'zzz'", 'self::FOO', 8)],
        );

        $this->expectException(ReplacementMismatchException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact], $dryRun);
    }

    /** @dataProvider dryRunModes */
    public function testIncorrectRecordedColumnIsRejected(bool $dryRun): void
    {
        $code = "<?php\n\$a = 'same'; \$b = 'same';";
        $artifact = $this->artifact([], [new Replacement(2, "'same'", 'self::FOO', column: 0)]);

        $this->expectException(ReplacementMismatchException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact], $dryRun);
    }

    /** @dataProvider dryRunModes */
    public function testIncorrectMultilineColumnIsRejected(bool $dryRun): void
    {
        $code = "<?php\n\$x = <<<END\nbody\nEND;";
        $artifact = $this->artifact([], [new Replacement(2, "<<<END\nbody\nEND", 'self::FOO', 4, 0)]);

        $this->expectException(ReplacementMismatchException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact], $dryRun);
    }

    /** @dataProvider dryRunModes */
    public function testStaleSpanIsRejected(bool $dryRun): void
    {
        $code = "<?php\nclass C\n{\n}";
        $artifact = $this->artifact(
            [],
            [new Replacement(7, "'aaa'", 'self::FOO', 999)],
        );

        $this->expectException(ReplacementMismatchException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact], $dryRun);
    }

    /**
     * A single-line replacement that precedes a multi-line span on the SAME
     * start line must still target the original line. The span (a heredoc body,
     * which carries a column) sorts first by descending column and shifts the
     * line count; if that shift were applied immediately, the earlier-column
     * `'admin'` edit would be sent to a line far above and silently skipped.
     * The heredoc here is a genuine usage site inside a method, not a const's
     * own declared value.
     */
    public function testSameLineReplacementBeforeSpanUsesOriginalLine(): void
    {
        $code = "<?php\nclass C\n{\n    public function f(): void\n    {\n"
            . "        foo('admin', <<<EOT\n"
            . "        body1\n"
            . "        body2\n"
            . "        body3\n"
            . "        EOT);\n"
            . "    }\n}";
        $line = "        foo('admin', <<<EOT";
        $adminColumn = strpos($line, "'admin'");
        $heredocColumn = strpos($line, '<<<EOT');
        $heredocRaw = "<<<EOT\n        body1\n        body2\n        body3\n        EOT";
        $artifact = $this->artifact(
            [],
            [
                new Replacement(6, "'admin'", 'self::ADMIN', column: $adminColumn),
                new Replacement(6, $heredocRaw, 'self::HEREDOC', 10, $heredocColumn),
            ],
        );

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);

        $this->assertStringContainsString('foo(self::ADMIN, self::HEREDOC);', $result);
        $this->assertStringNotContainsString("'admin'", $result);
        $this->assertStringNotContainsString('body1', $result);
    }

    public function testHeredocClosingLineColumnsSurviveChainedSpans(): void
    {
        $code = "<?php\nfoo(<<<ONE\nfirst\nONE, <<<TWO\nsecond\nTWO, 'suffix', 'suffix');";
        $artifact = $this->artifact([], [
            new Replacement(2, "<<<ONE\nfirst\nONE", 'self::ONE', 4, 4),
            new Replacement(4, "<<<TWO\nsecond\nTWO", 'self::TWO', 6, 5),
            new Replacement(6, "'suffix'", 'self::FIRST', column: 5),
            new Replacement(6, "'suffix'", 'self::SECOND', column: 15),
        ]);

        $this->assertSame(
            "<?php\nfoo(self::ONE, self::TWO, self::FIRST, self::SECOND);",
            new LineBasedRewriter()->rewrite($code, [$artifact]),
        );
        $this->assertSame($code, new LineBasedRewriter()->rewrite($code, [$artifact], true));
    }

    /** @dataProvider dryRunModes */
    public function testSingleLineClassInsertionIsRejected(bool $dryRun): void
    {
        $code = "<?php\nclass C { function f() { return 'admin'; } }";
        $artifact = $this->artifact(
            [new Insertion('C', ["    private const string FOO = 'admin';"])],
            [new Replacement(2, "'admin'", 'self::FOO')],
        );

        $this->expectException(UnsafeInsertionException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact], $dryRun);
    }

    /** @dataProvider dryRunModes */
    public function testMethodOpenedOnClassLineIsRejected(bool $dryRun): void
    {
        $code = "<?php\nclass C { function f() {\n    return 'admin';\n} }";
        $artifact = $this->artifact(
            [new Insertion('C', ["    private const string FOO = 'admin';"])],
            [new Replacement(3, "'admin'", 'self::FOO')],
        );

        $this->expectException(UnsafeInsertionException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact], $dryRun);
    }

    public function testClassBodyInsertion(): void
    {
        $code = "<?php\nclass C\n{\n    public function f(): void {}\n}";
        $artifact = $this->artifact(
            [new Insertion('C', ["    private const string FOO = 'admin';"])],
        );

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);

        $this->assertStringContainsString('private const string FOO =', $result);
        $this->assertLessThan(
            strpos($result, 'public function f'),
            strpos($result, 'private const string FOO'),
        );
    }

    public function testDuplicateConstIsNotReDeclared(): void
    {
        $code = "<?php\nclass C\n{\n    private const string FOO = 'admin';\n}";
        $artifact = $this->artifact(
            [new Insertion('C', ["    private const string FOO = 'admin';"])],
        );

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);

        $this->assertSame(1, substr_count($result, 'private const string FOO'));
    }

    /**
     * A `{` / `}` that is string content (the literal `}` in `"{x$name}"`) or a
     * `${` interpolation opener must not corrupt brace-depth tracking, or the
     * scan for existing constants stops early and a same-named constant already
     * declared below the method is re-declared.
     *
     * @dataProvider interpolatedStringBodies
     */
    public function testExistingConstantAfterInterpolatedStringIsNotDuplicated(string $returnExpression): void
    {
        $code = "<?php\nclass C\n{\n"
            . "    public function a(): string { \$name = 'x'; \$x = 'y'; return " . $returnExpression . "; }\n"
            . "    private const string FOO = 'admin';\n}";
        $artifact = $this->artifact(
            [new Insertion('C', ["    private const string FOO = 'admin';"])],
        );

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);

        $this->assertSame(1, substr_count($result, 'private const string FOO'));
    }

    public static function interpolatedStringBodies(): array
    {
        return [
            'curly-with-variable' => ['"{x$name}"'],
            'dollar-curly' => ['"${x}"'],
            'curly-open' => ['"{$x}"'],
        ];
    }

    /**
     * When a needle occurs more than once on a line, the recorded column selects
     * the exact token: an earlier same-text token (e.g. a constant initializer)
     * must not be rewritten instead of the actual usage.
     */
    public function testColumnTargetsLaterOccurrenceOnSameLine(): void
    {
        $line = "    private const string X = 'admin'; public function a(): string { return 'admin'; }";
        $code = "<?php\nclass C\n{\n" . $line . "\n}";
        $first = strpos($line, "'admin'");
        $column = strpos($line, "'admin'", $first + 1);
        $artifact = $this->artifact(
            [],
            [new Replacement(4, "'admin'", 'self::ADMIN', column: $column)],
        );

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);

        $this->assertStringContainsString("private const string X = 'admin';", $result);
        $this->assertStringContainsString('return self::ADMIN;', $result);
    }

    /**
     * Without a column (e.g. a stale or hand-built replacement) the rewriter
     * still falls back to the first matching substring.
     */
    public function testMissingColumnFallsBackToFirstSubstring(): void
    {
        $code = "<?php\nclass C\n{\n    public function f(): void\n    {\n        \$x = 'admin';\n    }\n}";
        $artifact = $this->artifact(
            [],
            [new Replacement(6, "'admin'", 'self::FOO')],
        );

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);

        $this->assertStringContainsString('$x = self::FOO;', $result);
        $this->assertStringNotContainsString("'admin'", $result);
    }

    /** @dataProvider existingCollisions */
    public function testExistingConstantCollisionIsRejected(string $declaration, bool $dryRun): void
    {
        $code = "<?php\nclass C\n{\n    " . $declaration . "\n    public function f() { return 'new'; }\n}";
        $artifact = $this->artifact(
            [new Insertion('C', ["    private const string shared = 'new';"])],
            [new Replacement(substr_count($code, "\n"), "'new'", 'self::shared')],
        );

        $this->expectException(ConstantNameCollisionException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact], $dryRun);
    }

    public static function existingCollisions(): array
    {
        return [
            ["private const string shared = 'old';", false],
            ["private const string shared = 'old';", true],
            ["private const string\n        shared = 'old';", false],
            ["private const string other = 'x', shared = 'old';", false],
            ["private const other = ['x', ['y']], shared = 'old';", false],
            ["private const shared = ('new');", false],
            ['private const string shared = OTHER;', false],
            ["private const shared = 'new';", false],
        ];
    }

    public function testMatchingExistingConstantIsReusedAndRewriteIsIdempotent(): void
    {
        $code = "<?php\nclass C\n{\n    private const string shared = 'new';\n"
            . "    public function f() { return 'new'; }\n}";
        $artifact = $this->artifact(
            [new Insertion('C', ["    private const string shared = 'new';"])],
            [new Replacement(5, "'new'", 'self::shared')],
        );
        $rewriter = new LineBasedRewriter();
        $result = $rewriter->rewrite($code, [$artifact]);

        $this->assertSame(1, substr_count($result, 'const string shared'));
        $this->assertStringContainsString('return self::shared;', $result);
        $this->assertSame($result, $rewriter->rewrite($result, [$artifact]));
    }

    /** @dataProvider signedScalarDeclarations */
    public function testMatchingSignedScalarConstantIsReused(string $type, string $value): void
    {
        $code = "<?php\nclass C\n{\n    private const $type shared = $value;\n"
            . "    public function f() { return $value; }\n}";
        $artifact = $this->artifact(
            [new Insertion('C', ["    private const $type shared = $value;"])],
            [new Replacement(5, $value, 'self::shared')],
        );

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);

        $this->assertSame(1, substr_count($result, "const $type shared"));
        $this->assertStringContainsString('return self::shared;', $result);
    }

    public static function signedScalarDeclarations(): array
    {
        return [['int', '-42'], ['float', '+3.5']];
    }

    /**
     * A constant whose name is a reserved keyword (e.g. `MATCH`, tokenized as
     * `T_MATCH` rather than `T_STRING`) must still be recognised as an existing
     * declaration and reused, not re-declared. The declared type token
     * (`string`) must not be mistaken for the name.
     */
    public function testKeywordNamedConstantIsReused(): void
    {
        $code = "<?php\nclass C\n{\n    private const string MATCH = 'new';\n"
            . "    public function f() { return 'new'; }\n}";
        $artifact = $this->artifact(
            [new Insertion('C', ["    private const string MATCH = 'new';"])],
            [new Replacement(5, "'new'", 'self::MATCH')],
        );

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);

        $this->assertSame(1, substr_count($result, 'const string MATCH'));
        $this->assertStringContainsString('return self::MATCH;', $result);
    }

    /** @dataProvider keywordNameCollisions */
    public function testKeywordNamedConstantCollisionIsRejected(string $declaration): void
    {
        $code = "<?php\nclass C\n{\n    " . $declaration . "\n    public function f() { return 'new'; }\n}";
        $artifact = $this->artifact(
            [new Insertion('C', ["    private const string MATCH = 'new';"])],
            [new Replacement(substr_count($code, "\n"), "'new'", 'self::MATCH')],
        );

        $this->expectException(ConstantNameCollisionException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact]);
    }

    public static function keywordNameCollisions(): array
    {
        return [
            'different-type' => ['private const int MATCH = 1;'],
            'non-scalar-value' => ['private const string MATCH = OTHER;'],
        ];
    }

    /** @dataProvider dryRunModes */
    public function testConflictingPlannedConstantNamesAreRejected(bool $dryRun): void
    {
        $code = "<?php\nclass C\n{\n    public function f() { return 'a' . 'b'; }\n}";
        $artifacts = [
            $this->artifact([new Insertion('C', ["    private const string shared = 'a';"])], [
                new Replacement(4, "'a'", 'self::shared'),
            ]),
            $this->artifact([new Insertion('C', ["    private const string shared = 'b';"])], [
                new Replacement(4, "'b'", 'self::shared'),
            ]),
        ];

        $this->expectException(ConstantNameCollisionException::class);
        new LineBasedRewriter()->rewrite($code, $artifacts, $dryRun);
    }

    public static function dryRunModes(): array
    {
        return [[false], [true]];
    }

    /** @dataProvider dryRunModes */
    public function testNonAsciiConstantCollisionIsRejected(bool $dryRun): void
    {
        $name = "\xc3\xa9";
        $code = "<?php\nclass C\n{\n    private const string $name = 'old';\n}";
        $artifact = $this->artifact([new Insertion('C', ["    private const string $name = 'new';"])]);

        $this->expectException(ConstantNameCollisionException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact], $dryRun);
    }

    /** @dataProvider dryRunModes */
    public function testNonAsciiPlannedConstantCollisionIsRejected(bool $dryRun): void
    {
        $name = "\xc3\xa9";
        $code = "<?php\nclass C\n{\n}";
        $artifacts = [
            $this->artifact([new Insertion('C', ["    private const string $name = 'a';"])]),
            $this->artifact([new Insertion('C', ["    private const string $name = 'b';"])]),
        ];

        $this->expectException(ConstantNameCollisionException::class);
        new LineBasedRewriter()->rewrite($code, $artifacts, $dryRun);
    }

    public function testIdenticalPlannedConstantsAreInsertedOnce(): void
    {
        $code = "<?php\nclass C\n{\n}";
        $artifact = $this->artifact([new Insertion('C', ["    private const string shared = 'a';"])]);

        $result = new LineBasedRewriter()->rewrite($code, [$artifact, $artifact]);

        $this->assertSame(1, substr_count($result, 'const string shared'));
    }

    public function testTopLevelEnumInsertion(): void
    {
        $code = "<?php\nclass C\n{\n}";
        $artifact = $this->artifact(
            [new Insertion('C', [
                'enum Status : string',
                '{',
                "    case ACTIVE = 'active';",
                '}',
            ], true)],
        );

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);

        $this->assertStringContainsString('enum Status : string', $result);
        $this->assertGreaterThan(strpos($result, 'class C'), strpos($result, 'enum Status'));
    }

    /** @dataProvider dryRunModes */
    public function testInvalidSourceProducesParseFailure(bool $dryRun): void
    {
        $code = "<?php\nclass C {}\nfunction broken( {";
        $artifact = $this->artifact([new Insertion('C', ['enum Status: string {}'], true)]);

        try {
            new LineBasedRewriter()->rewrite($code, [$artifact], $dryRun);
            $this->fail('Invalid source must be rejected.');
        } catch (ParseFailureException $parseFailureException) {
            $this->assertSame('Source could not be parsed into an AST.', $parseFailureException->getMessage());
            $this->assertInstanceOf(ParserError::class, $parseFailureException->getPrevious());
        }
    }

    public function testInjectedParserIsUsedOnlyForTopLevelInsertion(): void
    {
        $parser = $this->createMock(Parser::class);
        $parser->expects($this->once())->method('parse')->willReturn([]);
        $rewriter = new LineBasedRewriter($parser);
        $code = "<?php\nclass C\n{\n}";
        $rewriter->rewrite($code, [$this->artifact([new Insertion('C', ["    private const X = 'x';"])])]);
        $rewriter->rewrite($code, [$this->artifact([new Insertion('C', ['enum Status: string {}'], true)])]);
    }

    public function testTopLevelEnumInsertionAfterSingleLineClass(): void
    {
        $code = "<?php\nclass C {}\nclass Other {}";
        $artifact = $this->artifact([new Insertion('C', ['enum Status: string {}'], true)]);

        $this->assertSame(
            "<?php\nclass C {}\nenum Status: string {}\nclass Other {}",
            new LineBasedRewriter()->rewrite($code, [$artifact]),
        );
        $this->assertSame($code, new LineBasedRewriter()->rewrite($code, [$artifact], true));
    }

    /** @dataProvider unsafeTopLevelClosingLines */
    public function testTopLevelInsertionRejectsTrailingTokens(string $code, bool $dryRun): void
    {
        $artifact = $this->artifact([new Insertion('C', ['enum Status: string {}'], true)]);

        $this->expectException(UnsafeInsertionException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact], $dryRun);
    }

    public static function unsafeTopLevelClosingLines(): array
    {
        return [
            ["<?php\nnamespace N { class C {} }", false],
            ["<?php\nnamespace N { class C {} }", true],
            ["<?php\nclass C {} class Other {}", false],
            ["<?php\nclass C {} class Other {}", true],
            ["<?php\nnamespace N {\nclass C\n{\n} }", false],
            ["<?php\nnamespace N {\nclass C\n{\n} }", true],
        ];
    }

    /** @dataProvider dryRunModes */
    public function testSingleLineClassTopLevelEnumCollisionIsRejected(bool $dryRun): void
    {
        $code = "<?php\nclass C {}\nenum Status: string {}";
        $artifact = $this->artifact([new Insertion('C', ['enum Status: string {}'], true)]);

        $this->expectException(TypeNameCollisionException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact], $dryRun);
    }

    /** @dataProvider dryRunModes */
    public function testEmptySingleLineClassBodyInsertionIsRejected(bool $dryRun): void
    {
        $code = "<?php\nclass C {}";
        $artifact = $this->artifact([new Insertion('C', ["    private const string VALUE = 'value';"])]);

        $this->expectException(UnsafeInsertionException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact], $dryRun);
    }

    public function testAmbiguousClassInsertionIsRejectedInNormalAndDryRuns(): void
    {
        $code = "<?php\nnamespace One;\nclass C\n{\n}\nnamespace Two;\nclass C\n{\n}";
        foreach ([false, true] as $dryRun) {
            foreach ([false, true] as $topLevel) {
                $artifact = $this->artifact([new Insertion('C', [
                    $topLevel ? 'enum Status: string {}' : "    private const string VALUE = 'value';",
                ], $topLevel)]);
                try {
                    new LineBasedRewriter()->rewrite($code, [$artifact], $dryRun);
                    $this->fail('Ambiguous insertion must be rejected.');
                } catch (AmbiguousClassNameException $exception) {
                    $this->assertStringContainsString('C', $exception->getMessage());
                }
            }
        }
    }

    public function testClassNamesInStringsAndCommentsDoNotMakeInsertionAmbiguous(): void
    {
        $code = "<?php\nclass C\n{\n    // class C\n    private string \$s = 'class C';\n}";
        $artifact = $this->artifact([new Insertion('C', ["    private const string VALUE = 'value';"])]);

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);
        $this->assertStringContainsString('private const string VALUE', $result);
    }

    public function testInsertionAnchorsIgnoreCommentsStringsAndInterpolatedBraces(): void
    {
        $code = <<<'PHP'
            <?php
            // class C { }
            $text = 'class C { }';
            class /* declaration comment { */ C
            {
                public function value(string $name): string
                {
                    // }
                    return "{$name} }";
                }
            }
            class Other
            {
            }
            PHP;
        $artifact = $this->artifact([
            new Insertion('C', ["    private const string VALUE = 'value';"]),
            new Insertion('C', ['enum Status: string {', "    case Active = 'active';", '}'], true),
        ]);

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);

        $this->assertStringContainsString(
            "class /* declaration comment { */ C\n{\n    private const string VALUE",
            $result,
        );
        $this->assertStringContainsString(
            "    }\n}\nenum Status: string {\n    case Active = 'active';\n}\nclass Other",
            $result,
        );
        $this->assertSame($code, new LineBasedRewriter()->rewrite($code, [$artifact], true));
    }

    public function testExistingTopLevelEnumIsRejected(): void
    {
        $code = "<?php\nclass C\n{\n}\nenum Status : string\n{\n    case ACTIVE = 'active';\n}";
        $artifact = $this->artifact(
            [new Insertion('C', [
                'enum Status : string',
                '{',
                "    case ACTIVE = 'active';",
                '}',
            ], true)],
        );

        $this->expectException(TypeNameCollisionException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact]);
    }

    public function testMultiClassInsertionIsBottomUp(): void
    {
        $code = "<?php\nclass A\n{\n}\nclass B\n{\n}\n";
        $artifact = $this->artifact([
            new Insertion('A', ["    private const string A_FOO = 'a';"]),
            new Insertion('B', ["    private const string B_FOO = 'b';"]),
        ]);

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);

        $this->assertStringContainsString("class A\n{\n    private const string A_FOO", $result);
        $this->assertStringContainsString("class B\n{\n    private const string B_FOO", $result);
    }

    public function testInsertionForUnknownClassIsSkipped(): void
    {
        $code = "<?php\nclass C\n{\n}";
        $artifact = $this->artifact(
            [new Insertion('Missing', ["    private const string FOO = 'x';"])],
        );

        $this->assertSame($code, new LineBasedRewriter()->rewrite($code, [$artifact]));
    }

    /** @dataProvider dryRunModes */
    public function testStaleReplacementRejectsEntirePlan(bool $dryRun): void
    {
        $code = "<?php\nclass C\n{\n    public function f(): void\n    {\n"
            . "        \$x = 'admin';\n        \$y = 'user';\n    }\n}";
        $artifact = $this->artifact(
            [],
            [
                new Replacement(999, "'absent'", 'self::FOO'), // stale line
                new Replacement(6, "'admin'", 'self::FOO'),    // valid line
            ],
        );

        $this->expectException(ReplacementMismatchException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact], $dryRun);
    }

    /**
     * When one class is absent from the file, its body-insertion `continue`
     * must not abort insertions planned for a present class. A `break` mutant
     * would drop the present class's const entirely.
     */
    public function testMissingClassBodyInsertionDoesNotAbortOthers(): void
    {
        $code = "<?php\nclass A\n{\n}";
        $artifact = $this->artifact([
            new Insertion('Ghost', ["    private const string GHOST = 'g';"]),
            new Insertion('A', ["    private const string A_FOO = 'a';"]),
        ]);

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);

        $this->assertStringContainsString('private const string A_FOO', $result);
        $this->assertStringNotContainsString('GHOST', $result);
    }

    /**
     * Same guard as above, but for top-level enum insertions: a missing class
     * must not abort a present class's enum emission.
     */
    public function testMissingClassTopLevelInsertionDoesNotAbortOthers(): void
    {
        $code = "<?php\nclass A\n{\n}";
        $artifact = $this->artifact([
            new Insertion('Ghost', ['enum Ghost : string', '{', '}'], true),
            new Insertion('A', ['enum AStatus : string', '{', '}'], true),
        ]);

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);

        $this->assertStringContainsString('enum AStatus : string', $result);
        $this->assertStringNotContainsString('enum Ghost', $result);
    }

    public function testExistingTopLevelEnumIsRejectedDuringDryRun(): void
    {
        $code = "<?php\nclass A\n{\n}\nclass B\n{\n}\nenum Status : string\n{\n    case ACTIVE = 'active';\n}";
        $artifact = $this->artifact([
            new Insertion('A', ['enum Status : string', '{', "    case ACTIVE = 'active';", '}'], true),
            new Insertion('B', ['enum Other : string', '{', "    case ON = 'on';", '}'], true),
        ]);

        $this->expectException(TypeNameCollisionException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact], true);
    }

    public function testGeneratedEnumNamesCannotCollideCaseInsensitively(): void
    {
        $code = "<?php\nclass A\n{\n}\nclass B\n{\n}";
        $artifact = $this->artifact([
            new Insertion('A', ['enum Status: string {', '}'], true),
            new Insertion('B', ['enum STATUS: string {', '}'], true),
        ]);

        $this->expectException(TypeNameCollisionException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact]);
    }

    public function testEnumTextInGeneratedValuesAndCommentsDoesNotDeclareTypes(): void
    {
        $code = "<?php\nclass A\n{\n}\nclass Status\n{\n}";
        $artifact = $this->artifact([new Insertion('A', [
            'enum Result: string {',
            "    case Value = 'enum Status';",
            '    // enum Status',
            '    /* enum Status */',
            '}',
        ], true)]);

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);

        $this->assertStringContainsString("case Value = 'enum Status';", $result);
        $this->assertSame($code, new LineBasedRewriter()->rewrite($code, [$artifact], true));
    }

    public function testGeneratedEnumDeclarationWithCommentStillCollides(): void
    {
        $code = "<?php\nclass A\n{\n}\nclass Status\n{\n}";
        $artifact = $this->artifact([new Insertion('A', ['enum /* comment */ Status: string {', '}'], true)]);

        $this->expectException(TypeNameCollisionException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact]);
    }

    public function testGeneratedEnumCannotCollideWithClass(): void
    {
        $code = "<?php\nclass A\n{\n}\nclass STATUS\n{\n}";
        $artifact = $this->artifact([new Insertion('A', ['enum Status: string {', '}'], true)]);

        $this->expectException(TypeNameCollisionException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact]);
    }

    /** @dataProvider importedTypeCollisions */
    public function testGeneratedEnumCannotCollideWithImportedType(string $import, bool $dryRun): void
    {
        $code = "<?php\nnamespace Example;\n" . $import . "\nclass A {}";
        $artifact = $this->artifact([new Insertion('A', ['enum Status: string {}'], true)]);

        $this->expectException(TypeNameCollisionException::class);
        new LineBasedRewriter()->rewrite($code, [$artifact], $dryRun);
    }

    public static function importedTypeCollisions(): array
    {
        return [
            ['use Other\\Status;', false],
            ['use Other\\Different as STATUS;', true],
            ['use Other\\{Different as Status, Another};', false],
            ['use Other\\{function helper, Status};', true],
        ];
    }

    public function testFunctionAndConstantImportsDoNotCollideWithGeneratedEnum(): void
    {
        $code = "<?php\nnamespace Example;\nuse function Other\\status;\nuse const Other\\Status;\nclass A {}";
        $artifact = $this->artifact([new Insertion('A', ['enum Status: string {}'], true)]);

        $this->assertStringContainsString(
            'enum Status: string {}',
            new LineBasedRewriter()->rewrite($code, [$artifact]),
        );
    }

    public function testEnumAndConstantForSameClassAreBothInserted(): void
    {
        $code = "<?php\nclass A\n{\n}";
        $artifact = $this->artifact([
            new Insertion('A', ['enum Status: string {', "    case Active = 'active';", '}'], true),
            new Insertion('A', ["    private const string VALUE = 'value';"]),
        ]);

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);

        $this->assertStringContainsString("class A\n{\n    private const string VALUE = 'value';\n}", $result);
        $this->assertStringContainsString("}\nenum Status: string {", $result);
    }

    /**
     * Within one class, a const already declared must be skipped (the inner
     * `continue` in the per-insertion loop) WITHOUT dropping a subsequent new
     * const. A `break` mutant would omit the new const.
     */
    public function testDuplicateConstDoesNotAbortOtherConst(): void
    {
        $code = "<?php\nclass A\n{\n    private const string FOO = 'a';\n}";
        $artifact = $this->artifact([
            new Insertion('A', [
                "    private const string FOO = 'a';",
                "    private const string BAR = 'b';",
            ]),
        ]);

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);

        $this->assertStringContainsString('private const string BAR', $result);
        $this->assertSame(1, substr_count($result, 'private const string FOO'));
    }

    /**
     * When a class contributes no new consts (all already declared → empty
     * declaration lines → `continue`), a following class's insertion must
     * still apply. A `break` mutant would abort the second class.
     */
    public function testFullyDuplicateClassDoesNotAbortOtherClass(): void
    {
        $code = "<?php\nclass A\n{\n    private const string FOO = 'a';\n}\nclass B\n{\n}";
        $artifact = $this->artifact([
            new Insertion('A', ["    private const string FOO = 'a';"]),
            new Insertion('B', ["    private const string BAR = 'b';"]),
        ]);

        $result = new LineBasedRewriter()->rewrite($code, [$artifact]);

        $this->assertStringContainsString('private const string BAR', $result);
    }
}
