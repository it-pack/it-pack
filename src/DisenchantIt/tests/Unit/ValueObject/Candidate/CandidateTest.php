<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\ValueObject\Candidate;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\ValueObject\Candidate\Candidate;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralKind;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralRole;
use ItPack\DisenchantIt\ValueObject\Literal\StringLiteral;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(Candidate::class)]
final class CandidateTest extends Unit
{
    public function testCountReturnsOccurrenceCount(): void
    {
        $candidate = new Candidate(
            value: 'foo',
            constantName: 'FOO',
            occurrences: [
                new StringLiteral(
                    value: 'foo',
                    line: 1,
                    role: LiteralRole::Unclassified,
                    className: 'C',
                    methodName: 'm',
                    kind: LiteralKind::String->value,
                ),
                new StringLiteral(
                    value: 'foo',
                    line: 2,
                    role: LiteralRole::Unclassified,
                    className: 'D',
                    methodName: 'n',
                    kind: LiteralKind::String->value,
                ),
            ],
        );

        $this->assertSame(2, $candidate->count());
    }

    public function testCountReturnsZeroForNoOccurrences(): void
    {
        $candidate = new Candidate(value: 'foo', constantName: 'FOO', occurrences: []);

        $this->assertSame(0, $candidate->count());
    }
}
