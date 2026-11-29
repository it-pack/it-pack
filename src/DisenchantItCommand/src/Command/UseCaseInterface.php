<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

interface UseCaseInterface
{
    public function __invoke(RequestInterface $request): ResultInterface;
}
