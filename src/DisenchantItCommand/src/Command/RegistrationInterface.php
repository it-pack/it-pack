<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

use Closure;
use ItPack\CommandIt\Contract\Application\CommandRegistryInterface;

interface RegistrationInterface
{
    /** @param (Closure(RequestInterface): ResultInterface)|UseCaseInterface $useCase */
    public function register(
        CommandRegistryInterface $registry,
        CommandName $name,
        Closure|UseCaseInterface $useCase,
    ): void;
}
