<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

interface ApplicationFactoryInterface
{
    public function build(): ApplicationInterface;
}
