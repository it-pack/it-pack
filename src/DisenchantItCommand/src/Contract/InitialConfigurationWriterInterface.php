<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

interface InitialConfigurationWriterInterface
{
    public function write(string $directory): void;
}
