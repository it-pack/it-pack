<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\ValueObject\Rewrite;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\ValueObject\Rewrite\Replacement;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(Replacement::class)]
final class ReplacementTest extends Unit
{
    public function testConstructorDefaults(): void
    {
        $r = new Replacement(line: 5, needle: "'foo'", replacement: 'self::FOO');

        $this->assertSame(5, $r->line);
        $this->assertSame("'foo'", $r->needle);
        $this->assertSame('self::FOO', $r->replacement);
        $this->assertNull($r->endLine);
        $this->assertNull($r->column);
    }

    public function testEndLineCanBeSet(): void
    {
        $r = new Replacement(line: 1, needle: "'foo'", replacement: 'self::FOO', endLine: 3);

        $this->assertSame(3, $r->endLine);
    }

    public function testColumnCanBeSet(): void
    {
        $r = new Replacement(line: 1, needle: "'foo'", replacement: 'self::FOO', column: 7);

        $this->assertSame(7, $r->column);
    }
}
