<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScopeInterface;

interface PromotionDisenchanterFactoryInterface
{
    public function buildWithPromotion(
        DisenchantScopeInterface $scope,
        bool $flagSets,
        bool $backedEnums,
    ): DisenchanterInterface;
}
