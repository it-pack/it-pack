<?php

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Tests\Unit\Rule;

use ItPack\ToolsPhpstan\Support\AbstractSrcRule;
use PHPStan\Analyser\Scope;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class SourceScopeTest extends TestCase
{
    public function testCanonicalRootAndDirectoryBoundary(): void
    {
        $root = __DIR__.'/../../Support/Fixture/RequireInterface/src';
        $rule = new class($root) extends AbstractSrcRule {
            public function contains(Scope $scope): bool
            {
                return $this->isInSrc($scope);
            }

            public function relative(Scope $scope): string
            {
                return $this->relativePath($scope);
            }
        };

        $scope = $this->createStub(Scope::class);
        $scope->method('getFile')->willReturn($root.'/Classes.php');
        self::assertTrue($rule->contains($scope));
        self::assertSame('src/Classes.php', $rule->relative($scope));

        $outside = $this->createStub(Scope::class);
        $outside->method('getFile')->willReturn((string) realpath($root).'-other/Classes.php');
        self::assertFalse($rule->contains($outside));
    }
}
