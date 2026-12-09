<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScopeInterface;

interface NamingDisenchanterFactoryInterface
{
    /** @param array<string, mixed> $values */
    public function buildWithNaming(DisenchantScopeInterface $scope, array $values): DisenchanterInterface;
}
