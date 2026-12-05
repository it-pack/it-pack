<?php /** @noinspection ALL */
/** @noinspection PhpUnused */

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Tests\Support\Fixture\LeadingBackslash;

class ExampleClass
{
    public function imported(): \DateTimeImmutable // error: Leading-backslash reference "DateTimeImmutable" must be imported via a `use` statement instead of being inlined (RunIt T2.2).
    {
        return new \DateTimeImmutable();
    }

    public function explicit(): \DateTimeImmutable // error: Leading-backslash reference "DateTimeImmutable" must be imported via a `use` statement instead of being inlined (RunIt T2.2).
    {
        return new \DateTimeImmutable();
    }
}
