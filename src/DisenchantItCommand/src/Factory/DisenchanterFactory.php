<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Factory;

use ItPack\DisenchantIt\Contract\DisenchanterFactoryInterface;
use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantIt\Contract\Reporting\ExecutionRecorderInterface;
use ItPack\DisenchantIt\Factory\DisenchanterFactory as SdkDisenchanterFactory;

final readonly class DisenchanterFactory implements DisenchanterFactoryInterface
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
}
