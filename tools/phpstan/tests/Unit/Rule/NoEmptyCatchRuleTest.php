<?php

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Tests\Unit\Rule;

use ItPack\ToolsPhpstan\Rule\NoEmptyCatchRule;
use PHPStan\Rules\Rule;
use PHPUnit\Framework\Attributes\CoversClass;
use ShipMonk\PHPStanDev\RuleTestCase;

/**
 * @extends RuleTestCase<NoEmptyCatchRule>
 *
 * @internal
 */
#[CoversClass(NoEmptyCatchRule::class)]
final class NoEmptyCatchRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new NoEmptyCatchRule($this->srcDir());
    }

    public function testEmptyAndCommentOnlyCatchesAreFlagged(): void
    {
        $this->analyzeFiles([$this->srcDir().'/Catches.php']);
    }

    private function srcDir(): string
    {
        $dir = realpath(__DIR__.'/../../Support/Fixture/NoEmptyCatch/src');
        if (false === $dir) {
            throw new \RuntimeException('Fixture directory not found');
        }

        return $dir;
    }
}
