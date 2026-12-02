<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;

interface UseCaseInterface
{
    public function __invoke(RequestInterface $request): ResultInterface;
}
