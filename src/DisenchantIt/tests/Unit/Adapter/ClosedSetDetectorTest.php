<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Adapter;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\Grouping\ClosedSetDetector;
use ItPack\DisenchantIt\ValueObject\Candidate\Candidate;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralKind;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralRole;
use ItPack\DisenchantIt\ValueObject\Literal\NumberLiteral;
use ItPack\DisenchantIt\ValueObject\Literal\StringLiteral;
use ItPack\DisenchantIt\ValueObject\Source\NamingContext;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ClosedSetDetector::class)]
final class ClosedSetDetectorTest extends Unit
{
    private ClosedSetDetector $detector;

    protected function setUp(): void
    {
        $this->detector = new ClosedSetDetector();
    }

    /**
     * @param list<string> $values
     */
    private function candidate(string $variableName, array $values): Candidate
    {
        $occurrences = [];
        $line = 10;
        foreach ($values as $value) {
            $occurrences[] = new StringLiteral(
                value: $value,
                line: $line++,
                role: LiteralRole::Unclassified,
                className: 'C',
                methodName: 'f',
                raw: "'" . $value . "'",
                namingContext: new NamingContext(variableName: $variableName),
            );
        }

        return new Candidate($values[0], 'NAME', $occurrences);
    }

    private function detect(Candidate $candidate): bool
    {
        $groups = $this->detector->detect(['k' => $candidate]);

        return $groups['k']->isClosedSet;
    }

    public function testClosedSetWhenSharedVariableAndSeveralDistinctValues(): void
    {
        $group = $this->detector
            ->detect(['k' => $this->candidate('status', ['new', 'active', 'closed'])])['ctx:status'];

        $this->assertTrue($group->isClosedSet);
        $this->assertSame('status', $group->proposedEnumName);
    }

    public function testSingleOccurrenceIsNotClosed(): void
    {
        $this->assertFalse($this->detect($this->candidate('status', ['only'])));
    }

    public function testPreservesOccurrencesOutsideAClosedContext(): void
    {
        $statusNew = $this->candidate('status', ['new'])->occurrences[0];
        $statusActive = $this->candidate('status', ['active'])->occurrences[0];
        $otherNew = $this->candidate('other', ['new'])->occurrences[0];
        $groups = $this->detector->detect([
            'new' => new Candidate('new', 'NEW_VALUE', [$statusNew, $otherNew]),
            'active' => new Candidate('active', 'ACTIVE_VALUE', [$statusActive]),
        ]);

        $this->assertSame([$statusNew, $statusActive], $groups['ctx:status']->candidate->occurrences);
        $this->assertFalse($groups['new']->isClosedSet);
        $this->assertSame('NEW_VALUE', $groups['new']->candidate->constantName);
        $this->assertSame([$otherNew], $groups['new']->candidate->occurrences);
        $this->assertArrayNotHasKey('active', $groups);
    }

    public function testPreservesClosedAndOrdinaryGroupsWhenKeysCollide(): void
    {
        $statusNew = $this->candidate('status', ['new'])->occurrences[0];
        $statusActive = $this->candidate('status', ['active'])->occurrences[0];
        $other = $this->candidate('other', ['ctx:status'])->occurrences[0];
        $another = $this->candidate('another', ['other'])->occurrences[0];
        $groups = $this->detector->detect([
            'new' => new Candidate('new', 'NEW_VALUE', [$statusNew]),
            'active' => new Candidate('active', 'ACTIVE_VALUE', [$statusActive]),
            'ctx:status' => new Candidate('ctx:status', 'OTHER_VALUE', [$other]),
            'ctx:status:residual' => new Candidate('other', 'ANOTHER_VALUE', [$another]),
        ]);

        $this->assertTrue($groups['ctx:status']->isClosedSet);
        $this->assertSame([$statusNew, $statusActive], $groups['ctx:status']->candidate->occurrences);
        $this->assertSame([$another], $groups['ctx:status:residual']->candidate->occurrences);
        $this->assertFalse($groups['ctx:status:residual:residual']->isClosedSet);
        $this->assertSame([$other], $groups['ctx:status:residual:residual']->candidate->occurrences);
    }

    public function testConsumedCandidateKeyDoesNotRenameClosedGroup(): void
    {
        $candidate = $this->candidate('status', ['new', 'active']);
        $groups = $this->detector->detect(['ctx:status' => $candidate]);

        $this->assertCount(1, $groups);
        $this->assertTrue($groups['ctx:status']->isClosedSet);
        $this->assertSame($candidate->occurrences, $groups['ctx:status']->candidate->occurrences);
    }

    public function testResidualFallbackDoesNotOverwriteAnotherClosedGroup(): void
    {
        $status = $this->candidate('status', ['new', 'active']);
        $otherStatus = $this->candidate('status:residual', ['open', 'closed']);
        $other = $this->candidate('other', ['value']);
        $groups = $this->detector->detect([
            'status' => $status,
            'other-status' => $otherStatus,
            'ctx:status' => $other,
        ]);

        $this->assertSame($status->occurrences, $groups['ctx:status']->candidate->occurrences);
        $this->assertTrue($groups['ctx:status:residual']->isClosedSet);
        $this->assertSame($otherStatus->occurrences, $groups['ctx:status:residual']->candidate->occurrences);
        $this->assertSame($other->occurrences, $groups['ctx:status:residual:residual']->candidate->occurrences);
        $this->assertFalse($groups['ctx:status:residual:residual']->isClosedSet);
    }

    public function testSameVariableSingleDistinctValueIsNotClosed(): void
    {
        // Repeated identical value (one distinct value) is not a stable enum set.
        $this->assertFalse($this->detect($this->candidate('status', ['new', 'new', 'new'])));
    }

    public function testDifferentVariablesAreNotClosed(): void
    {
        $occurrences = [
            new StringLiteral(
                value: 'a',
                line: 1,
                role: LiteralRole::Unclassified,
                className: 'C',
                methodName: 'f',
                raw: "'a'",
                namingContext: new NamingContext(variableName: 'first'),
            ),
            new StringLiteral(
                value: 'b',
                line: 2,
                role: LiteralRole::Unclassified,
                className: 'C',
                methodName: 'f',
                raw: "'b'",
                namingContext: new NamingContext(variableName: 'second'),
            ),
        ];

        $this->assertFalse($this->detect(new Candidate('a', 'NAME', $occurrences)));
    }

    public function testNoNamingContextIsNotClosed(): void
    {
        // e.g. literals returned from a function — no variable to anchor to.
        $occurrences = [
            new StringLiteral(
                value: 'x',
                line: 1,
                role: LiteralRole::Unclassified,
                className: 'C',
                methodName: 'f',
                raw: "'x'",
            ),
            new StringLiteral(
                value: 'y',
                line: 2,
                role: LiteralRole::Unclassified,
                className: 'C',
                methodName: 'f',
                raw: "'y'",
            ),
        ];

        $this->assertFalse($this->detect(new Candidate('x', 'NAME', $occurrences)));
    }

    public function testNamingContextWithNullVariableNameIsNotClosed(): void
    {
        // NamingContext exists but variableName is null — no anchor variable.
        $occurrences = [
            new StringLiteral(
                value: 'a',
                line: 1,
                role: LiteralRole::Unclassified,
                className: 'C',
                methodName: 'f',
                raw: "'a'",
                namingContext: new NamingContext(comment: 'hint'),
            ),
            new StringLiteral(
                value: 'b',
                line: 2,
                role: LiteralRole::Unclassified,
                className: 'C',
                methodName: 'f',
                raw: "'b'",
                namingContext: new NamingContext(comment: 'hint'),
            ),
        ];

        $this->assertFalse($this->detect(new Candidate('a', 'NAME', $occurrences)));
    }

    public function testMixedKindsAreNotClosed(): void
    {
        $occurrences = [
            new StringLiteral(
                value: 'a',
                line: 1,
                role: LiteralRole::Unclassified,
                className: 'C',
                methodName: 'f',
                raw: "'a'",
                namingContext: new NamingContext(variableName: 'v'),
            ),
            new NumberLiteral(
                kind: LiteralKind::Int->value,
                value: '1',
                raw: '1',
                line: 2,
                role: LiteralRole::NumericExpression,
                className: 'C',
                methodName: 'f',
                namingContext: new NamingContext(variableName: 'v'),
            ),
        ];

        $this->assertFalse($this->detect(new Candidate('a', 'NAME', $occurrences)));
    }

    public function testArrayKeyLiteralRoleUsesValueContextKey(): void
    {
        // Array key literals are excluded from closed-set membership (the key
        // is the context, not a member), so they fall through to val: context.
        $occurrences = [
            new StringLiteral(
                value: 'a',
                line: 1,
                role: LiteralRole::ArrayKeyLiteral,
                className: 'C',
                methodName: 'f',
                raw: "'a'",
            ),
        ];

        $groups = $this->detector->detect(['k' => new Candidate('a', 'NAME', $occurrences)]);

        $this->assertArrayHasKey('k', $groups);
        $this->assertFalse($groups['k']->isClosedSet);
    }
}
