<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Dispatch;

use Closure;
use ItPack\CommandIt\Contract\Application\CommandRegistryInterface;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use ItPack\DisenchantItCommand\Command\UseCase\UseCaseInterface;

interface RegistrationInterface
{
    /** @param (Closure(RequestInterface): ResultInterface)|UseCaseInterface $useCase */
    public function register(
        CommandRegistryInterface $registry,
        CommandName $name,
        Closure|UseCaseInterface $useCase,
    ): void;
}
