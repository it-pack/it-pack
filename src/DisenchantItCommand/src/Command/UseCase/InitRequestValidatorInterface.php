<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use ItPack\DisenchantItCommand\Command\Request\InitRequestInterface;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;

interface InitRequestValidatorInterface
{
    public function validate(RequestInterface $request): InitRequestInterface;
}
