<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

final class OutputFormat
{
    private const array VALID_FORMATS = ['text', 'json'];

    /** @phpstan-assert-if-true 'text'|'json' $format */
    public static function isValid(mixed $format): bool
    {
        return in_array($format, self::VALID_FORMATS, true);
    }
}
