<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Request;

enum OutputFormat: string
{
    public const string DEFAULT = self::TEXT;

    public const string TEXT = 'text';

    public const string JSON = 'json';

    case Text = self::TEXT;
    case Json = self::JSON;

    /** @phpstan-assert-if-true 'text'|'json' $format */
    public static function isValid(mixed $format): bool
    {
        return array_any(
            self::cases(),
            fn (self $case): bool => $format === $case->value,
        );
    }
}
