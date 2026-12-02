<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

use ItPack\DisenchantItCommand\ValueObject\RelativePathPolicy;

trait ReportMetadataValidation
{
    private static function isSafePath(string $path): bool
    {
        return RelativePathPolicy::isValid($path);
    }

    private static function isSafeIdentifier(string $value): bool
    {
        return preg_match('/\A[a-zA-Z][a-zA-Z0-9_.-]{0,63}\z/D', $value) === 1;
    }
}
