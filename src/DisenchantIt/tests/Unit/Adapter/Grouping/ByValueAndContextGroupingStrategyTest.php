<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Adapter\Grouping;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\Grouping\ByValueAndContextGroupingStrategy;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralKind;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralRole;
use ItPack\DisenchantIt\ValueObject\Literal\NumberLiteral;
use ItPack\DisenchantIt\ValueObject\Source\NamingContext;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ByValueAndContextGroupingStrategy::class)]
final class ByValueAndContextGroupingStrategyTest extends Unit
{
    public function testGroupKeyIncludesKindValueAndSignature(): void
    {
        $strategy = new ByValueAndContextGroupingStrategy();
        $lit = new NumberLiteral(
            kind: LiteralKind::Int->value,
            value: '100',
            raw: '100',
            line: 1,
            role: LiteralRole::Unclassified,
            className: 'C',
            methodName: 'm',
            namingContext: new NamingContext(variableName: 'timeoutMs'),
        );

        $this->assertSame('i:100||timeoutMs|', $strategy->groupKey($lit));
    }

    public function testGroupKeyUsesFPrefixForFloats(): void
    {
        $strategy = new ByValueAndContextGroupingStrategy();
        $lit = new NumberLiteral(
            kind: LiteralKind::Float->value,
            value: '3.14',
            raw: '3.14',
            line: 1,
            role: LiteralRole::Unclassified,
            className: 'C',
            methodName: 'm',
        );

        $this->assertSame('f:3.14|', $strategy->groupKey($lit));
    }

    public function testGroupKeyDifferentiatesSameValueDifferentContext(): void
    {
        $strategy = new ByValueAndContextGroupingStrategy();
        $a = new NumberLiteral(
            kind: LiteralKind::Int->value,
            value: '100',
            raw: '100',
            line: 1,
            role: LiteralRole::Unclassified,
            className: 'C',
            methodName: 'm',
            namingContext: new NamingContext(variableName: 'timeoutMs'),
        );
        $b = new NumberLiteral(
            kind: LiteralKind::Int->value,
            value: '100',
            raw: '100',
            line: 1,
            role: LiteralRole::Unclassified,
            className: 'C',
            methodName: 'm',
            namingContext: new NamingContext(variableName: 'retryMs'),
        );

        $this->assertNotSame($strategy->groupKey($a), $strategy->groupKey($b));
    }
}
