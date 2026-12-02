<?php

declare(strict_types=1);

namespace Tests\Support;

use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;

final readonly class ConfigurationRequestFixture implements RequestInterface
{
    public CommandName $command;

    public ?array $paths;

    public ?string $config;

    public ?bool $dryRun;

    public ?array $excludes;

    public ?string $format;

    public function __construct()
    {
        $this->command = CommandName::ConfigValidate;
        $this->paths = null;
        $this->config = 'config.json';
        $this->dryRun = null;
        $this->excludes = null;
        $this->format = null;
    }
}
