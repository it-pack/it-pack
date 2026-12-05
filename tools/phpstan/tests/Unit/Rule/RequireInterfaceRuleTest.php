<?php

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Tests\Unit\Rule;

use ItPack\ToolsPhpstan\Rule\RequireInterfaceRule;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPUnit\Framework\Attributes\CoversClass;
use ShipMonk\PHPStanDev\RuleTestCase;

/**
 * @extends RuleTestCase<RequireInterfaceRule>
 *
 * @internal
 */
#[CoversClass(RequireInterfaceRule::class)]
final class RequireInterfaceRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new RequireInterfaceRule(
            $this->srcDir(),
            ['src/ExemptDirectory'],
            ['src/Exempt.php'],
            self::getContainer()->getByType(ReflectionProvider::class),
        );
    }

    public function testInheritedInterfacesAndExemptions(): void
    {
        $files = [
            $this->srcDir().'/Classes.php',
            $this->srcDir().'/Exempt.php',
            $this->srcDir().'/ExemptDirectory/Exempt.php',
        ];

        require_once $files[0];
        require_once $files[1];
        require_once $files[2];

        $this->analyzeFiles($files);
    }

    private function srcDir(): string
    {
        $dir = realpath(__DIR__.'/../../Support/Fixture/RequireInterface/src');
        if (false === $dir) {
            throw new \RuntimeException('Fixture directory not found');
        }

        return $dir;
    }
}
