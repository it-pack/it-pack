<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Factory;

use ItPack\DisenchantIt\Contract\DisenchanterFactoryInterface;
use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantIt\Contract\Reporting\ExecutionRecorderInterface;
use ItPack\DisenchantIt\Factory\DisenchanterFactory as SdkDisenchanterFactory;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScopeInterface;
use ItPack\DisenchantItCommand\Contract\PromotionDisenchanterFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ScopedDisenchanterFactoryInterface;

final readonly class DisenchanterFactory implements
    DisenchanterFactoryInterface,
    ScopedDisenchanterFactoryInterface,
    PromotionDisenchanterFactoryInterface
{
    public function __construct(private ?ExecutionRecorderInterface $recorder = null)
    {
    }

    public function build(): DisenchanterInterface
    {
        return SdkDisenchanterFactory::create(
            recorder: $this->recorder,
        )->build();
    }

    public function buildWithScope(DisenchantScopeInterface $scope): DisenchanterInterface
    {
        return $this->buildWithPromotion($scope, true, true);
    }

    public function buildWithPromotion(
        DisenchantScopeInterface $scope,
        bool $flagSets,
        bool $backedEnums,
    ): DisenchanterInterface {
        return SdkDisenchanterFactory::createWithScope(
            $scope,
            recorder: $this->recorder,
            flagSets: $flagSets,
            backedEnums: $backedEnums,
        )->build();
    }
}
