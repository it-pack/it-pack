<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\ValueObject;

final class RelativePathPolicy
{
    public static function isValid(string $path, bool $allowRoot = false): bool
    {
        return ($allowRoot && $path === '') || ($path !== ''
            && strlen($path) <= 4096
            && preg_match('/\A(?!\/)(?!.*(?:\A|\/)\.{1,2}(?:\/|\z))(?!.*\/\/)[^\\\\:\p{C}]+(?<!\/)\z/u', $path) === 1);
    }
}
