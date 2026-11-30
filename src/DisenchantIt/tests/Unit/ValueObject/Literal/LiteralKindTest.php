<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\ValueObject\Literal;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralKind;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(LiteralKind::class)]
final class LiteralKindTest extends Unit
{
    public function testToPhpKeywordReturnsBackedValue(): void
    {
        $this->assertSame('string', LiteralKind::String->toPhpKeyword());
        $this->assertSame('int', LiteralKind::Int->toPhpKeyword());
        $this->assertSame('float', LiteralKind::Float->toPhpKeyword());
    }

    public function testFromKindParsesBackedValue(): void
    {
        $this->assertSame(LiteralKind::Int, LiteralKind::fromKind('int'));
        $this->assertSame(LiteralKind::Float, LiteralKind::fromKind('float'));
    }
}
