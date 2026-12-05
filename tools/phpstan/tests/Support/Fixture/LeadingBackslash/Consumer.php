<?php

declare(strict_types=1);

namespace ItPack\ToolsPhpstan\Tests\Support\Fixture\LeadingBackslash;

use DateTimeImmutable;

final class Consumer
{
    public function normalImported(): DateTimeImmutable
    {
        return new DateTimeImmutable();
    }

    public function normalExplicit(): \DateTimeImmutable // error: Leading-backslash reference "DateTimeImmutable" must be imported via a `use` statement instead of being inlined (RunIt T2.2).
    {
        return new \DateTimeImmutable();
    }
}
