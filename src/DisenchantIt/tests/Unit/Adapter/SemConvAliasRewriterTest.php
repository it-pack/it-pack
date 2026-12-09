<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Adapter;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\SemConv\SemConvAliasRewriter;
use ItPack\DisenchantIt\Contract\Reporting\ExecutionRecorderInterface;
use ItPack\DisenchantIt\ValueObject\Execution\DisenchantOccurrence;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralKind;
use ItPack\DisenchantIt\ValueObject\Rewrite\ConstantPlacement;
use ItPack\DisenchantIt\ValueObject\SemConv\SemConvConfig;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(SemConvAliasRewriter::class)]
final class SemConvAliasRewriterTest extends Unit
{
    private function rewriter(): SemConvAliasRewriter
    {
        return new SemConvAliasRewriter(new SemConvConfig(), new ParserFactory()->createForNewestSupportedVersion());
    }

    private function placement(string $name, string $className = 'C'): ConstantPlacement
    {
        return new ConstantPlacement($className, $name, 'x', LiteralKind::String->value, []);
    }

    public function testEmptyPlacementsReturnsCodeUnchanged(): void
    {
        $code = "<?php\nclass C {}\n";

        $this->assertSame($code, $this->rewriter()->rewrite($code, []));
    }

    public function testRewritesDeclarationToFullyQualifiedAlias(): void
    {
        $code = "<?php\nnamespace App;\n\nclass C {\n    private const string FOO = 'x';\n}\n";
        $result = $this->rewriter()->rewrite($code, [$this->placement('FOO')]);

        $this->assertStringContainsString('private const string FOO = \\Generated\\SemConv::FOO;', $result);
        $this->assertSame($result, $this->rewriter()->rewrite($result, [$this->placement('FOO')]));
    }

    public function testAlreadyAliasedIsIdempotent(): void
    {
        $code = "<?php\nnamespace App;\n\nuse Generated\\SemConv;\n\n"
            . "class C {\n    private const string FOO = SemConv::FOO;\n}\n";

        $this->assertSame($code, $this->rewriter()->rewrite($code, [$this->placement('FOO')]));
    }

    public function testPlacementNotInCodeLeavesCodeUnchanged(): void
    {
        $code = "<?php\nclass C {\n    private const string BAR = 'y';\n}\n";

        $this->assertSame($code, $this->rewriter()->rewrite($code, [$this->placement('FOO')]));
    }

    public function testOnlyMatchingClassAndValueAreRewritten(): void
    {
        $code = <<<'PHP'
            <?php
            namespace App;
            class Other {
                private const string FOO = 'other';
            }
            class C {
                private const string FOO = 'x';
                public function method(): void {
                    $nested = new class { private const string FOO = 'x'; };
                }
            }
            PHP;
        $expected = str_replace("private const string FOO = 'x';\n    public", 'private const string FOO = '
            . "\\Generated\\SemConv::FOO;\n    public", $code);

        $this->assertSame($expected, $this->rewriter()->rewrite($code, [$this->placement('FOO')]));
    }

    public function testConditionalClassDeclarationIsRewritten(): void
    {
        $code = "<?php\nif (true) {\n    class C {\n        private const string FOO = 'x';\n    }\n}\n";
        $expected = str_replace(
            "private const string FOO = 'x'",
            'private const string FOO = ' . '\\Generated\\SemConv::FOO',
            $code,
        );

        $this->assertSame($expected, $this->rewriter()->rewrite($code, [$this->placement('FOO')]));
    }

    public function testDifferentValueAndAmbiguousClassNamesAreUntouched(): void
    {
        $different = "<?php\nclass C {\n    private const string FOO = 'other';\n}\n";
        $ambiguous = "<?php\nnamespace A { class C { const FOO = 'x'; } }\n"
            . "namespace B { class C { const FOO = 'x'; } }\n";

        $this->assertSame($different, $this->rewriter()->rewrite($different, [$this->placement('FOO')]));
        $this->assertSame($ambiguous, $this->rewriter()->rewrite($ambiguous, [$this->placement('FOO')]));
    }

    public function testAmbiguousClassRecordsOccurrenceAndDoesNotRewrite(): void
    {
        $code = "<?php\nnamespace A { class C { const FOO = 'x'; } }\n"
            . "namespace B { class C { const FOO = 'x'; } }\n";
        $recorder = $this->createMock(ExecutionRecorderInterface::class);
        $recorder->expects($this->once())->method('record')->with($this->equalTo(new DisenchantOccurrence(
            'disenchant.it.semconv.ambiguous_class.v1',
            ['className' => 'C', 'matches' => 2],
        )));

        $this->assertSame($code, $this->rewriter()->rewrite($code, [$this->placement('FOO')], $recorder));
    }

    public function testCaseInsensitiveAmbiguityDoesNotAliasEitherDeclaration(): void
    {
        $code = "<?php\nnamespace A { class C { const FOO = 'x'; } }\n"
            . "namespace B { class c { const FOO = 'x'; } }\n";

        $this->assertSame($code, $this->rewriter()->rewrite($code, [$this->placement('FOO')]));
    }

    public function testMissingOrUniqueClassDoesNotRecordAmbiguity(): void
    {
        $code = "<?php\nclass C { const FOO = 'x'; }\n";
        $recorder = $this->createMock(ExecutionRecorderInterface::class);
        $recorder->expects($this->never())->method('record');

        $this->assertSame(
            "<?php\nclass C { const FOO = \\Generated\\SemConv::FOO; }\n",
            $this->rewriter()->rewrite($code, [$this->placement('FOO', 'Missing'), $this->placement('FOO')], $recorder),
        );
    }

    public function testMultiplePlacementsAndImportConflict(): void
    {
        $code = "<?php\nnamespace App;\nuse Other\\SemConv;\n"
            . "class A { const FOO = 'x'; }\nclass C { const FOO = 'x'; }\n";
        $expected = str_replace("= 'x'", '= \\Generated\\SemConv::FOO', $code);

        $this->assertSame($expected, $this->rewriter()->rewrite(
            $code,
            [$this->placement('FOO', 'A'), $this->placement('FOO')],
        ));
    }

    public function testHighPrecisionFloatIsRewrittenUsingExactDetectionValue(): void
    {
        $literal = '0.12345678901234567';
        $code = "<?php\nclass C {\n    private const float RATIO = $literal;\n}\n";
        /** @noinspection PrintfScanfArgumentsInspection */
        $placement = new ConstantPlacement(
            'C',
            'RATIO',
            sprintf('%.17h', (float) $literal),
            LiteralKind::Float->value,
            [],
        );

        $this->assertSame(
            "<?php\nclass C {\n    private const float RATIO = \\Generated\\SemConv::RATIO;\n}\n",
            $this->rewriter()->rewrite($code, [$placement]),
        );

        $different = str_replace($literal, '0.12345678901234568', $code);
        $this->assertSame($different, $this->rewriter()->rewrite($different, [$placement]));
    }

    public function testInvalidSourceIsUntouched(): void
    {
        $code = "<?php class C { const FOO = 'x';";
        $this->assertSame($code, $this->rewriter()->rewrite($code, [$this->placement('FOO')]));
    }

    public function testDuplicatePlacementsApplyOneEdit(): void
    {
        $code = "<?php\nclass C { const FOO = 'x'; }\n";
        $placement = $this->placement('FOO');

        $this->assertSame(
            "<?php\nclass C { const FOO = \\Generated\\SemConv::FOO; }\n",
            $this->rewriter()->rewrite($code, [$placement, $placement]),
        );
    }
}
