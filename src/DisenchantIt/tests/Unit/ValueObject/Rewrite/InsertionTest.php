<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\ValueObject\Rewrite;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\ValueObject\Rewrite\Insertion;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(Insertion::class)]
final class InsertionTest extends Unit
{
    public function testConstructorDefaults(): void
    {
        $ins = new Insertion(className: 'C', lines: ['private const string X = 1;']);

        $this->assertSame('C', $ins->className);
        $this->assertSame(['private const string X = 1;'], $ins->lines);
        $this->assertFalse($ins->topLevel);
    }

    public function testTopLevelCanBeTrue(): void
    {
        $ins = new Insertion(className: 'E', lines: ['enum E: int { case A = 1; }'], topLevel: true);

        $this->assertTrue($ins->topLevel);
    }
}
