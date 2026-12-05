<?php

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Tests\Unit\Rule;

use ItPack\ToolsPhpstan\Rule\RequireInterfaceRule;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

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
            __DIR__.'/../../Support/Fixture/RequireInterface/src',
            ['src/ExemptDirectory'],
            ['src/Exempt.php'],
            self::getContainer()->getByType(ReflectionProvider::class),
        );
    }

    public function testInheritedInterfacesAndExemptions(): void
    {
        require_once __DIR__.'/../../Support/Fixture/RequireInterface/src/Classes.php';
        require_once __DIR__.'/../../Support/Fixture/RequireInterface/src/Exempt.php';
        require_once __DIR__.'/../../Support/Fixture/RequireInterface/src/ExemptDirectory/Exempt.php';

        $this->analyse([
            __DIR__.'/../../Support/Fixture/RequireInterface/src/Classes.php',
            __DIR__.'/../../Support/Fixture/RequireInterface/src/Exempt.php',
            __DIR__.'/../../Support/Fixture/RequireInterface/src/ExemptDirectory/Exempt.php',
        ], [
            ['Concrete class ParentWithoutInterface must implement an interface (RunIt M13.2).', 27],
            ['Concrete class Missing must implement an interface (RunIt M13.2).', 31],
        ]);
    }
}
