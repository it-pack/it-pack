<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

use Throwable;

interface InitialConfigurationWriterInterface
{
    /**
     * @throws Throwable when the destination directory is invalid or the configuration file cannot be created or written.
     */
    public function write(string $directory): void;
}
