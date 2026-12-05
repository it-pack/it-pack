<?php

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Tests\Unit\Rule;

use ItPack\ToolsPhpstan\Rule\ForbidLeadingBackslashReferenceRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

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
        $srcRoot = realpath(__DIR__.'/../../Support/Fixture/LeadingBackslash');
        if (false === $srcRoot) {
            throw new \RuntimeException('Fixture directory not found');
        }

        return new ForbidLeadingBackslashReferenceRule($srcRoot);
    }

    public function testTraitReferences(): void
    {
        require_once __DIR__.'/../../Support/Fixture/LeadingBackslash/ExampleTrait.php';

        $message = 'Leading-backslash reference "DateTimeImmutable" must be imported via a `use` statement '
            .'instead of being inlined (RunIt T2.2).';

        $this->analyse([
            __DIR__.'/../../Support/Fixture/LeadingBackslash/ExampleTrait.php',
        ], [
            [$message, 9],
            [$message, 14],
        ]);
    }

    public function testClassReferences(): void
    {
        require_once __DIR__.'/../../Support/Fixture/LeadingBackslash/Consumer.php';

        $message = 'Leading-backslash reference "DateTimeImmutable" must be imported via a `use` statement '
            .'instead of being inlined (RunIt T2.2).';

        $this->analyse([
            __DIR__.'/../../Support/Fixture/LeadingBackslash/Consumer.php',
        ], [
            [$message, 16],
        ]);
    }
}
