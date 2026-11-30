<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Adapter;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\SemConv\SemConvAliasRewriter;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralKind;
use ItPack\DisenchantIt\ValueObject\Rewrite\ConstantPlacement;
use ItPack\DisenchantIt\ValueObject\SemConv\SemConvConfig;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(SemConvAliasRewriter::class)]
final class SemConvAliasRewriterTest extends Unit
{
    private function rewriter(): SemConvAliasRewriter
    {
        return new SemConvAliasRewriter(new SemConvConfig());
    }

    private function placement(string $name, string $className = 'C'): ConstantPlacement
    {
        return new ConstantPlacement($className, $name, 'x', LiteralKind::String->value, []);
    }

    public function testEmptyPlacementsReturnsCodeUnchanged(): void
    {
        $code = "<?php\nclass C {}\n";

        $this->assertSame($code, $this->rewriter()->rewrite($code, []));
    }

    public function testRewritesDeclarationToAliasAndAddsUse(): void
    {
        $code = "<?php\nnamespace App;\n\nclass C {\n    private const string FOO = 'x';\n}\n";
        $result = $this->rewriter()->rewrite($code, [$this->placement('FOO')]);

        $this->assertStringContainsString('private const string FOO = SemConv::FOO;', $result);
        $this->assertStringContainsString('use Generated\\SemConv;', $result);
    }

    public function testAlreadyAliasedIsIdempotent(): void
    {
        $code = "<?php\nnamespace App;\n\nuse Generated\\SemConv;\n\n"
            . "class C {\n    private const string FOO = SemConv::FOO;\n}\n";

        $this->assertSame($code, $this->rewriter()->rewrite($code, [$this->placement('FOO')]));
    }

    public function testPlacementNotInCodeLeavesCodeUnchanged(): void
    {
        $code = "<?php\nclass C {\n    private const string BAR = 'y';\n}\n";

        $this->assertSame($code, $this->rewriter()->rewrite($code, [$this->placement('FOO')]));
    }
}
