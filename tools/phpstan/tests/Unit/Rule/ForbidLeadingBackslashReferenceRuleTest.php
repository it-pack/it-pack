<?php

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Tests\Unit\Rule;

use ItPack\ToolsPhpstan\Rule\ForbidLeadingBackslashReferenceRule;
use PHPStan\Rules\Rule;
use PHPUnit\Framework\Attributes\CoversClass;
use ShipMonk\PHPStanDev\RuleTestCase;

/**
 * @extends RuleTestCase<ForbidLeadingBackslashReferenceRule>
 *
 * @internal
 */
#[CoversClass(ForbidLeadingBackslashReferenceRule::class)]
final class ForbidLeadingBackslashReferenceRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new ForbidLeadingBackslashReferenceRule($this->fixtureDir());
    }

    public function testTraitReferences(): void
    {
        $file = $this->fixtureDir().'/ExampleTrait.php';
        require_once $file;

        $this->analyzeFiles([$file]);
    }

    public function testClassReferences(): void
    {
        $file = $this->fixtureDir().'/Consumer.php';
        require_once $file;

        $this->analyzeFiles([$file]);
    }

    private function fixtureDir(): string
    {
        $dir = realpath(__DIR__.'/../../Support/Fixture/LeadingBackslash');
        if (false === $dir) {
            throw new \RuntimeException('Fixture directory not found');
        }

        return $dir;
    }
}
