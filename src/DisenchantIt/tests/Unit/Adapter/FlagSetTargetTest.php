<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Adapter;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\Naming\NameSlugifier;
use ItPack\DisenchantIt\Adapter\Rewriting\FlagSetTarget;
use ItPack\DisenchantIt\Exception\MixedConstantGroupException;
use ItPack\DisenchantIt\Factory\DisenchanterFactory;
use ItPack\DisenchantIt\Factory\PromotionTargetFactory;
use ItPack\DisenchantIt\ValueObject\Candidate\Candidate;
use ItPack\DisenchantIt\ValueObject\Candidate\GroupedCandidate;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralKind;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralRole;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralSubkind;
use ItPack\DisenchantIt\ValueObject\Literal\NumberLiteral;
use ItPack\DisenchantIt\ValueObject\Rewrite\ReplacementInterface;
use ItPack\DisenchantIt\ValueObject\Rewrite\TargetKind;
use ItPack\DisenchantIt\ValueObject\Source\NamingContext;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(FlagSetTarget::class)]
final class FlagSetTargetTest extends Unit
{
    private function flagOccurrence(int|string $value, int $line, ?string $variable = 'mode'): NumberLiteral
    {
        return new NumberLiteral(
            kind: LiteralKind::Int->value,
            value: (string) $value,
            raw: (string) $value,
            line: $line,
            role: LiteralRole::NumericExpression,
            className: 'C',
            methodName: 'f',
            namingContext: $variable === null ? null : new NamingContext(variableName: $variable),
            subkind: LiteralSubkind::Bitmask,
        );
    }

    private function flagCandidate(NumberLiteral ...$occurrences): Candidate
    {
        return new Candidate($occurrences[0]->value, 'FLAG', $occurrences);
    }

    private function flagGroup(NumberLiteral ...$occurrences): GroupedCandidate
    {
        return new GroupedCandidate($this->flagCandidate(...$occurrences));
    }

    private function target(): FlagSetTarget
    {
        return new FlagSetTarget(new NameSlugifier());
    }

    public function testSupportsTrueForBitmaskPowersOfTwoSharedVariable(): void
    {
        $target = $this->target();

        $this->assertTrue($target->supports($this->flagGroup(
            $this->flagOccurrence(1, 5),
            $this->flagOccurrence(2, 6),
        )));
    }

    public function testSupportsFalseWhenNotBitmask(): void
    {
        $lit = new NumberLiteral(
            kind: LiteralKind::Int->value,
            value: '1',
            raw: '1',
            line: 5,
            role: LiteralRole::NumericExpression,
            className: 'C',
            methodName: 'f',
            namingContext: new NamingContext(variableName: 'mode'),
            subkind: LiteralSubkind::Unknown,
        );

        $this->assertFalse($this->target()->supports($this->flagGroup($lit, $this->flagOccurrence(2, 6))));
    }

    public function testSupportsFalseWhenNotPowerOfTwo(): void
    {
        $this->assertFalse($this->target()->supports($this->flagGroup(
            $this->flagOccurrence(3, 5),
            $this->flagOccurrence(2, 6),
        )));
    }

    public function testSupportsFalseWhenDifferentVariables(): void
    {
        $this->assertFalse($this->target()->supports($this->flagGroup(
            $this->flagOccurrence(1, 5, 'a'),
            $this->flagOccurrence(2, 6, 'b'),
        )));
    }

    public function testSupportsFalseWhenSingleOccurrence(): void
    {
        $this->assertFalse($this->target()->supports($this->flagGroup(
            $this->flagOccurrence(1, 5),
        )));
    }

    public function testBuildEmitsFlagConstsAndSelfReferences(): void
    {
        $target = $this->target();
        $artifact = $target->build($this->flagGroup(
            $this->flagOccurrence(1, 5),
            $this->flagOccurrence(2, 6),
        ));

        $this->assertSame(TargetKind::FlagSet, $artifact->kind);
        $this->assertSame([], $artifact->placements, 'flag sets are not collected into SemConv');

        $insertion = $artifact->insertions[0];
        $this->assertFalse($insertion->topLevel, 'flags are class-level consts');
        $this->assertSame('C', $insertion->className);

        $source = implode("\n", $insertion->lines);
        $this->assertStringContainsString('public const int Mode1 = 1;', $source);
        $this->assertStringContainsString('public const int Mode2 = 2;', $source);

        $byNeedle = [];
        foreach ($artifact->replacements as $r) {
            $byNeedle[$r->needle] = $r->replacement;
        }
        $this->assertSame('self::Mode1', $byNeedle['1']);
        $this->assertSame('self::Mode2', $byNeedle['2']);
    }

    public function testBuildPreservesCombinedBitwiseExpression(): void
    {
        $target = $this->target();
        // Both flags on the same line as `1 | 2`.
        $artifact = $target->build($this->flagGroup(
            $this->flagOccurrence(1, 5),
            $this->flagOccurrence(2, 5),
        ));

        $source = implode("\n", $artifact->insertions[0]->lines);
        $this->assertStringContainsString('public const int Mode1 = 1;', $source);
        $this->assertStringContainsString('public const int Mode2 = 2;', $source);

        // Each literal is replaced independently; the `|` stays, yielding
        // `self::Mode1 | self::Mode2` after the rewriter applies both edits.
        $needles = array_map(static fn (ReplacementInterface $r): string => $r->needle, $artifact->replacements);
        $this->assertSame(['1', '2'], $needles);
    }

    public function testCompositePrefersFlagSetOverClassConstant(): void
    {
        $composite = PromotionTargetFactory::create()->build();

        $group = $this->flagGroup(
            $this->flagOccurrence(1, 5),
            $this->flagOccurrence(2, 6),
        );

        $this->assertTrue($composite->supports($group));
        $this->assertSame(TargetKind::FlagSet, $composite->build($group)->kind);
    }

    public function testCompositeCanDisableFlagSets(): void
    {
        $composite = PromotionTargetFactory::create(flagSets: false, backedEnums: false)->build();
        $group = $this->flagGroup(
            $this->flagOccurrence(1, 5),
            $this->flagOccurrence(2, 6),
        );

        $this->expectException(MixedConstantGroupException::class);
        $composite->build($group);
    }

    public function testSupportsFalseWhenNoSharedNamingContext(): void
    {
        $this->assertFalse($this->target()->supports($this->flagGroup(
            $this->flagOccurrence(1, 5, null),
            $this->flagOccurrence(2, 6, null),
        )));
    }

    public function testBuildEmptyReturnsNoop(): void
    {
        $artifact = $this->target()->build(new GroupedCandidate(new Candidate('x', 'FLAG', [])));

        $this->assertSame(TargetKind::FlagSet, $artifact->kind);
        $this->assertSame([], $artifact->insertions);
    }

    public function testBuildSkipsDuplicateValue(): void
    {
        $artifact = $this->target()->build($this->flagGroup(
            $this->flagOccurrence(1, 5),
            $this->flagOccurrence(1, 6),
        ));

        $source = implode("\n", $artifact->insertions[0]->lines);
        $this->assertSame(1, substr_count($source, 'public const int Mode1 = 1;'));
    }

    public function testFlagNameUsesValueAndDeclarationPreservesRawToken(): void
    {
        $hex = new NumberLiteral(
            kind: LiteralKind::Int->value,
            value: '16',
            raw: '0x10',
            line: 5,
            role: LiteralRole::NumericExpression,
            className: 'C',
            methodName: 'f',
            namingContext: new NamingContext(variableName: 'mode'),
            subkind: LiteralSubkind::Bitmask,
        );
        $artifact = $this->target()->build($this->flagGroup($hex, $this->flagOccurrence(16, 6)));

        $this->assertSame(['    public const int Mode16 = 0x10;'], $artifact->insertions[0]->lines);
        $this->assertSame('self::Mode16', $artifact->replacements[0]->replacement);
        $this->assertSame('self::Mode16', $artifact->replacements[1]->replacement);
    }

    public function testEndToEndRewritePromotesFlagsAndIsIdempotent(): void
    {
        $disenchanter = DisenchanterFactory::create()->build();

        $code = <<<'PHP'
            <?php

            declare(strict_types=1);

            final class Widget
            {
                public function permissions(): int
                {
                    $mode = 2 | 4 | 8;

                    return $mode;
                }
            }

            PHP;

        $rewritten = $disenchanter->rewrite($code);

        $this->assertStringContainsString('public const int Mode2 = 2;', $rewritten);
        $this->assertStringContainsString('public const int Mode4 = 4;', $rewritten);
        $this->assertStringContainsString('public const int Mode8 = 8;', $rewritten);
        $this->assertStringContainsString('$mode = self::Mode2 | self::Mode4 | self::Mode8;', $rewritten);

        // Second pass must not change the already-rewritten source.
        $this->assertSame($rewritten, $disenchanter->rewrite($rewritten));
    }

    public function testDisenchanterFactoryCanDisableFlagPromotion(): void
    {
        $code = <<<'PHP'
            <?php
            final class Widget
            {
                public function permissions(): int
                {
                    $mode = 2 | 4 | 8;
                    return $mode;
                }
            }
            PHP;

        $this->expectException(MixedConstantGroupException::class);
        DisenchanterFactory::create(flagSets: false, backedEnums: false)->build()->rewrite($code);
    }
}
