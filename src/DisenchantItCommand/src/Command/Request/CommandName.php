<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Request;

enum CommandName: string
{
    case Detect = 'detect';
    case Check = 'check';
    case Fix = 'fix';
    case ConfigValidate = 'config:validate';
    case ConfigExplain = 'config:explain';
    case Init = 'init';

    public function supportsFormat(): bool
    {
        return match ($this) {
            self::Detect, self::ConfigValidate, self::ConfigExplain, self::Init => true,
            self::Check, self::Fix => false,
        };
    }

    public function supportsPaths(): bool
    {
        return match ($this) {
            self::Detect, self::Check, self::Fix => true,
            self::ConfigValidate, self::ConfigExplain, self::Init => false,
        };
    }

    public function supportsDryRun(): bool
    {
        return $this === self::Fix;
    }

    public function supportsDirectory(): bool
    {
        return $this === self::Init;
    }

    public function supportsConfig(): bool
    {
        return !$this->supportsDirectory();
    }
}
