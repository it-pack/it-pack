<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScopeInterface;

/**
 * Port for converting validated scope configuration values into a DisenchantScope.
 */
interface ScopeConfigurationFactoryInterface
{
    /**
     * @param array<string, mixed> $scopeValues
     */
    public function create(array $scopeValues, bool $convertFqcnToClassConst): DisenchantScopeInterface;
}
