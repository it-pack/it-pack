<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Adapter;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\Naming\NameSlugifier;
use ItPack\DisenchantIt\Adapter\Rewriting\BackedEnumTarget;
use ItPack\DisenchantIt\Exception\MixedConstantGroupException;
use ItPack\DisenchantIt\Exception\UnsafeEnumPromotionException;
use ItPack\DisenchantIt\Factory\DisenchanterFactory;
use ItPack\DisenchantIt\Factory\PromotionTargetFactory;
use ItPack\DisenchantIt\ValueObject\Candidate\Candidate;
use ItPack\DisenchantIt\ValueObject\Candidate\GroupedCandidate;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralKind;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralRole;
use ItPack\DisenchantIt\ValueObject\Literal\NumberLiteral;
use ItPack\DisenchantIt\ValueObject\Literal\StringLiteral;
use ItPack\DisenchantIt\ValueObject\Rewrite\TargetKind;
use ItPack\DisenchantIt\ValueObject\Source\NamingContext;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(BackedEnumTarget::class)]
final class BackedEnumTargetTest extends Unit
{
    private function closedCandidate(array $values): Candidate
    {
        $occurrences = [];
        $line = 10;
        foreach ($values as $value) {
            $occurrences[] = new StringLiteral(
                value: $value,
                line: $line++,
                role: LiteralRole::Unclassified,
                className: 'StatusMachine',
                methodName: 'label',
                raw: "'" . $value . "'",
                namingContext: new NamingContext(variableName: 'status'),
            );
        }

        return new Candidate($values[0], 'STATUS', $occurrences);
    }

    private function closedGroup(array $values): GroupedCandidate
    {
        return new GroupedCandidate($this->closedCandidate($values), true, 'status');
    }

    private function target(): BackedEnumTarget
    {
        return new BackedEnumTarget(new NameSlugifier());
    }

    public function testSupportsOnlyClosedSets(): void
    {
        $target = $this->target();

        $this->assertTrue($target->supports($this->closedGroup(['new', 'active', 'closed'])));
        $this->assertFalse($target->supports(new GroupedCandidate($this->closedCandidate(['lonely']))));
    }

    public function testCompositeCanDisableBackedEnums(): void
    {
        $group = $this->closedGroup(['new', 'active', 'closed']);

        $this->assertSame(TargetKind::Enum, PromotionTargetFactory::create()->build()->build($group)->kind);
        $this->expectException(MixedConstantGroupException::class);
        PromotionTargetFactory::create(backedEnums: false)->build()->build($group);
    }

    public function testBuildsTopLevelBackedEnumWithCasesAndReferences(): void
    {
        $target = $this->target();
        $artifact = $target->build($this->closedGroup(['new', 'active', 'closed']));

        $this->assertSame(TargetKind::Enum, $artifact->kind);
        $this->assertCount(3, $artifact->replacements);
        $this->assertSame([], $artifact->placements, 'enums are not collected into SemConv');

        $insertion = $artifact->insertions[0];
        $this->assertTrue($insertion->topLevel, 'enum is inserted at file top level');
        $this->assertSame('StatusMachine', $insertion->className);

        $enumSource = implode("\n", $insertion->lines);
        $this->assertStringContainsString('enum Status: string {', $enumSource);
        $this->assertStringContainsString("case New = 'new';", $enumSource);
        $this->assertStringContainsString("case Active = 'active';", $enumSource);
        $this->assertStringContainsString("case Closed = 'closed';", $enumSource);

        $byValue = [];
        foreach ($artifact->replacements as $r) {
            $byValue[$r->needle] = $r->replacement;
        }
        $this->assertSame('Status::New->value', $byValue["'new'"]);
        $this->assertSame('Status::Active->value', $byValue["'active'"]);
        $this->assertSame('Status::Closed->value', $byValue["'closed'"]);
    }

    public function testCaseNamesArePascalCased(): void
    {
        $target = $this->target();
        $artifact = $target->build($this->closedGroup(['role:admin', 'role-user']));

        $enumSource = implode("\n", $artifact->insertions[0]->lines);
        $this->assertStringContainsString("case RoleAdmin = 'role:admin';", $enumSource);
        $this->assertStringContainsString("case RoleUser = 'role-user';", $enumSource);
    }

    private function candidateWithValues(array $values): Candidate
    {
        $occurrences = [];
        $line = 10;
        foreach ($values as $value) {
            $occurrences[] = new StringLiteral(
                value: $value,
                line: $line++,
                role: LiteralRole::Unclassified,
                className: 'StatusMachine',
                methodName: 'label',
                raw: "'" . $value . "'",
                namingContext: new NamingContext(variableName: 'status'),
            );
        }

        return new Candidate($values[0], 'STATUS', $occurrences);
    }

    public function testBuildEmptyOccurrencesReturnsNoop(): void
    {
        $artifact = $this->target()->build(new GroupedCandidate(new Candidate('x', 'STATUS', [])));

        $this->assertSame(TargetKind::Enum, $artifact->kind);
        $this->assertSame([], $artifact->insertions);
        $this->assertSame([], $artifact->replacements);
    }

    public function testDuplicateValueSkipsSecondCase(): void
    {
        $artifact = $this->target()->build(new GroupedCandidate($this->candidateWithValues(['new', 'new'])));

        $enumSource = implode("\n", $artifact->insertions[0]->lines);
        $this->assertSame(1, substr_count($enumSource, "= 'new';"));
        $this->assertStringContainsString("case New = 'new';", $enumSource);
        $this->assertSame('Disenchanted::New->value', $artifact->replacements[0]->replacement);
        $this->assertSame('Disenchanted::New->value', $artifact->replacements[1]->replacement);
    }

    public function testFloatClosedSetIsNotSupported(): void
    {
        $literal = new NumberLiteral(
            kind: LiteralKind::Float->value,
            value: '1.5',
            raw: '1.5',
            line: 1,
            role: LiteralRole::NumericExpression,
            className: 'C',
            methodName: 'f',
        );

        $this->assertFalse(
            $this->target()
                ->supports(
                    new GroupedCandidate(
                        new Candidate('1.5', 'VALUE', [$literal]),
                        true,
                    ),
                ),
        );
    }

    public function testCaseNameCollisionGetsNumericSuffix(): void
    {
        // 'foo-bar' and 'foo_bar' both slugify to 'FooBar' → second gets a suffix.
        $artifact = $this->target()->build(new GroupedCandidate($this->candidateWithValues(['foo-bar', 'foo_bar'])));

        $enumSource = implode("\n", $artifact->insertions[0]->lines);
        $this->assertStringContainsString("case FooBar = 'foo-bar';", $enumSource);
        $this->assertStringContainsString("case FooBar2 = 'foo_bar';", $enumSource);
    }

    public function testEnumNameDefaultsToDisenchantedWhenProposedEmpty(): void
    {
        $group = new GroupedCandidate($this->candidateWithValues(['a', 'b']), true);
        $artifact = $this->target()->build($group);

        $enumSource = implode("\n", $artifact->insertions[0]->lines);
        $this->assertStringContainsString('enum Disenchanted: string {', $enumSource);
    }

    /** @dataProvider reservedNames */
    public function testReservedEnumNamesFailClosed(string $name): void
    {
        $group = new GroupedCandidate($this->closedCandidate(['new', 'active']), true, $name);

        $this->expectException(UnsafeEnumPromotionException::class);
        $this->target()->build($group);
    }

    public static function reservedNames(): array
    {
        return [['match'], ['int'], ['self'], ['true']];
    }

    public function testClosedSetSpanningClassesFailsClosed(): void
    {
        $candidate = $this->closedCandidate(['new']);
        $other = new StringLiteral(
            value: 'active',
            line: 20,
            role: LiteralRole::Unclassified,
            className: 'OtherMachine',
            methodName: 'label',
            raw: "'active'",
        );
        $group = new GroupedCandidate(
            new Candidate('new', 'STATUS', [$candidate->occurrences[0], $other]),
            true,
            'status',
        );

        $this->expectException(UnsafeEnumPromotionException::class);
        $this->target()->build($group);
    }

    public function testEnumRewritePreservesRuntimeValuesInSeparateProcesses(): void
    {
        $source = <<<'PHP'
            <?php
            namespace PromotionRuntime;
            class Machine {
                public function values(): array {
                    $status = 'new';
                    $values[] = $status;
                    $status = 'active';
                    $values[] = $status;
                    return $values;
                }
            }
            echo json_encode((new Machine())->values(), JSON_THROW_ON_ERROR);
            PHP;
        $rewritten = DisenchanterFactory::create()->build()->rewrite($source);
        $this->assertStringContainsString('enum Status:', $rewritten);

        $results = [];
        foreach ([$source, $rewritten] as $program) {
            $process = proc_open([PHP_BINARY], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            fwrite($pipes[0], $program);
            fclose($pipes[0]);
            $results[] = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $error);
        }

        self::assertSame('["new","active"]', $results[0]);
        self::assertSame($results[0], $results[1]);
    }

    /** @dataProvider unsafeSources */
    public function testRewriteRejectsUnsafeEnumInBothModes(string $source, bool $dryRun): void
    {
        $this->expectException(UnsafeEnumPromotionException::class);
        DisenchanterFactory::create()->build()->rewrite($source, dryRun: $dryRun);
    }

    public static function unsafeSources(): array
    {
        $reserved = <<<'PHP'
            <?php
            class First {
                function f() { $match = 'new'; $match = 'active'; }
            }
            PHP;
        $namespaces = <<<'PHP'
            <?php
            namespace A;
            class First {
                function f() { $status = 'new'; }
            }
            namespace B;
            class Second {
                function f() { $status = 'active'; }
            }
            PHP;

        return [[$reserved, false], [$reserved, true], [$namespaces, false], [$namespaces, true]];
    }
}
