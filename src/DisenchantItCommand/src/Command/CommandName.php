<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

enum CommandName: string
{
    case Detect = 'detect';
    case Check = 'check';
    case Fix = 'fix';
    case ConfigValidate = 'config:validate';
    case ConfigExplain = 'config:explain';
}
