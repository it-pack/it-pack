<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

trait ReportMetadataValidation
{
    private static function isSafePath(string $path): bool
    {
        return $path !== ''
            && strlen($path) <= 4096
            && preg_match('/\A(?!\/)(?!.*(?:\A|\/)\.{1,2}(?:\/|\z))(?!.*\/\/)[^\\\\:\p{C}]+(?<!\/)\z/u', $path) === 1;
    }

    private static function isSafeIdentifier(string $value): bool
    {
        return preg_match('/\A[a-zA-Z][a-zA-Z0-9_.-]{0,63}\z/D', $value) === 1;
    }
}
