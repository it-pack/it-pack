<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Request;

interface RequestInterface
{
    public CommandName $command { get; }

    /** @var ?list<string> */
    public ?array $paths { get; }

    public ?string $config { get; }

    public ?bool $dryRun { get; }

    /** @var ?list<string> */
    public ?array $excludes { get; }

    public ?string $format { get; }

}
