<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

use JsonSerializable;

interface FindingInterface extends JsonSerializable
{
    public ?string $path {
        get;
    }

    public ?int $line {
        get;
    }

    public ?string $role {
        get;
    }
}
