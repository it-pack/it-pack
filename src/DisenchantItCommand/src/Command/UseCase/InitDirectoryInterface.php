<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

interface InitDirectoryInterface
{
    public function resolve(string $directory, string $workingDirectory): string;
}
