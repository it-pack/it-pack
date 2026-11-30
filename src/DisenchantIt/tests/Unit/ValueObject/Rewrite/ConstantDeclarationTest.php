<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\ValueObject\Rewrite;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\ValueObject\Rewrite\ConstantDeclaration;
use ItPack\DisenchantIt\ValueObject\Rewrite\Visibility;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ConstantDeclaration::class)]
final class ConstantDeclarationTest extends Unit
{
    public function testConstructorDefaults(): void
    {
        $decl = new ConstantDeclaration(
            name: 'FOO',
            valueExpression: "'x'",
            typeKeyword: 'string',
        );

        $this->assertSame('FOO', $decl->name);
        $this->assertSame("'x'", $decl->valueExpression);
        $this->assertSame('string', $decl->typeKeyword);
        $this->assertSame(Visibility::Private, $decl->visibility);
    }

    public function testToCodeLineRendersDeclaration(): void
    {
        $decl = new ConstantDeclaration(
            name: 'FOO',
            valueExpression: "'x'",
            typeKeyword: 'string',
            visibility: Visibility::Private,
        );

        $this->assertSame("    private const string FOO = 'x';", $decl->toCodeLine());
    }

    public function testToCodeLineWithCustomIndent(): void
    {
        $decl = new ConstantDeclaration(
            name: 'FOO',
            valueExpression: "'x'",
            typeKeyword: 'string',
        );

        $this->assertSame("        private const string FOO = 'x';", $decl->toCodeLine(indent: 8));
    }
}
