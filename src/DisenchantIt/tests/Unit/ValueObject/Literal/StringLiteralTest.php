<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\ValueObject\Literal;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralKind;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralRole;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralSubkind;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralValueObjectTrait;
use ItPack\DisenchantIt\ValueObject\Literal\StringLiteral;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(StringLiteral::class)]
#[CoversClass(LiteralValueObjectTrait::class)]
final class StringLiteralTest extends Unit
{
    public function testConstructorDefaults(): void
    {
        $lit = new StringLiteral(
            value: 'foo',
            line: 1,
            role: LiteralRole::Unclassified,
            className: 'C',
            methodName: 'm',
        );

        $this->assertSame('foo', $lit->value);
        $this->assertSame(1, $lit->line);
        $this->assertSame(LiteralRole::Unclassified, $lit->role);
        $this->assertSame('C', $lit->className);
        $this->assertSame('m', $lit->methodName);
        $this->assertSame(LiteralKind::String->value, $lit->kind);
        $this->assertSame('', $lit->raw);
        $this->assertNull($lit->namingContext);
        $this->assertSame(LiteralSubkind::Unknown, $lit->subkind);
        $this->assertSame(0, $lit->endLine);
        $this->assertFalse($lit->isClassnameString);
        $this->assertSame("'foo'", $lit->needle());
    }

    public function testAllPropertiesCanBeSet(): void
    {
        $lit = new StringLiteral(
            value: 'bar',
            line: 2,
            role: LiteralRole::ArrayKeyLiteral,
            className: 'D',
            methodName: 'n',
            kind: LiteralKind::Int->value,
            raw: "'bar'",
            endLine: 5,
            isClassnameString: true,
        );

        $this->assertSame('bar', $lit->value);
        $this->assertSame(5, $lit->endLine);
        $this->assertTrue($lit->isClassnameString);
    }

    public function testNeedlePreservesRawStringToken(): void
    {
        $lit = new StringLiteral(
            value: 'foo',
            line: 1,
            role: LiteralRole::Unclassified,
            className: 'C',
            methodName: 'm',
            raw: '"f\\x6fo"',
        );

        $this->assertSame('"f\\x6fo"', $lit->needle());
    }

    public function testNeedleFallsBackToVarExportWhenRawEmpty(): void
    {
        // When raw is empty string, needle() falls back to var_export($value, true)
        $lit = new StringLiteral(
            value: "foo\nbar",
            line: 1,
            role: LiteralRole::Unclassified,
            className: 'C',
            methodName: 'm',
            raw: '',
        );

        $this->assertSame(var_export("foo\nbar", true), $lit->needle());
    }
}
