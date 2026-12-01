<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

interface InitRequestInterface extends RequestInterface
{
    public ?string $directory { get; }
}
