<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Adapter\Grouping;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\Grouping\ByValueGroupingStrategy;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralKind;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralRole;
use ItPack\DisenchantIt\ValueObject\Literal\StringLiteral;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ByValueGroupingStrategy::class)]
final class ByValueGroupingStrategyTest extends Unit
{
    public function testGroupKeyReturnsLiteralValue(): void
    {
        $strategy = new ByValueGroupingStrategy();
        $lit = new StringLiteral(
            value: 'admin-user',
            line: 1,
            role: LiteralRole::Unclassified,
            className: 'C',
            methodName: 'm',
            kind: LiteralKind::String->value,
        );

        $this->assertSame('admin-user', $strategy->groupKey($lit));
    }

    public function testGroupKeySameValueSameKey(): void
    {
        $strategy = new ByValueGroupingStrategy();
        $a = new StringLiteral(
            value: 'admin-user',
            line: 1,
            role: LiteralRole::Unclassified,
            className: 'C',
            methodName: 'm',
            kind: LiteralKind::String->value,
        );
        $b = new StringLiteral(
            value: 'admin-user',
            line: 2,
            role: LiteralRole::Unclassified,
            className: 'D',
            methodName: 'n',
            kind: LiteralKind::String->value,
        );

        $this->assertSame($strategy->groupKey($a), $strategy->groupKey($b));
    }
}
