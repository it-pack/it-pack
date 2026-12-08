<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Factory;

use ItPack\DisenchantIt\Adapter\Naming\DictionaryNameResolver;
use ItPack\DisenchantIt\Contract\DisenchanterFactoryInterface;
use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantIt\Contract\Naming\DictionaryNameResolverInterface;
use ItPack\DisenchantIt\Contract\Reporting\ExecutionRecorderInterface;
use ItPack\DisenchantIt\Factory\DisenchanterFactory as SdkDisenchanterFactory;
use ItPack\DisenchantIt\ValueObject\Naming\NameCasing;
use ItPack\DisenchantIt\ValueObject\Naming\NamePolicy;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScopeInterface;
use ItPack\DisenchantItCommand\Contract\NamingDisenchanterFactoryInterface;
use ItPack\DisenchantItCommand\Contract\PromotionDisenchanterFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ScopedDisenchanterFactoryInterface;

final readonly class DisenchanterFactory implements
    DisenchanterFactoryInterface,
    ScopedDisenchanterFactoryInterface,
    PromotionDisenchanterFactoryInterface,
    NamingDisenchanterFactoryInterface
{
    public function __construct(
        private ?ExecutionRecorderInterface $recorder = null,
        private ?NamePolicy $namePolicy = null,
        private ?DictionaryNameResolverInterface $dictionary = null,
    ) {
    }

    public function build(): DisenchanterInterface
    {
        return SdkDisenchanterFactory::create(
            recorder: $this->recorder,
            namePolicy: $this->namePolicy,
            dictionary: $this->dictionary,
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
            namePolicy: $this->namePolicy,
            dictionary: $this->dictionary,
            flagSets: $flagSets,
            backedEnums: $backedEnums,
        )->build();
    }

    public function buildWithNaming(DisenchantScopeInterface $scope, array $values): DisenchanterInterface
    {
        $naming = $this->section($values, 'naming');
        $dictionary = $this->section($values, 'dictionary');
        $promotion = $this->section($values, 'promotion');
        $dictionary = $this->dictionaryValues($dictionary);
        return SdkDisenchanterFactory::createWithScope(
            $scope,
            recorder: $this->recorder,
            namePolicy: new NamePolicy(
                $this->stringSetting($naming, 'prefix', ''),
                $this->stringSetting($naming, 'suffix', ''),
                NameCasing::from($this->stringSetting($naming, 'casing', 'none')),
            ),
            dictionary: new DictionaryNameResolver($dictionary),
            flagSets: $this->boolSetting($promotion, 'flagSets'),
            backedEnums: $this->boolSetting($promotion, 'backedEnums'),
        )->build();
    }

    /** @param array<mixed> $values */
    private function stringSetting(array $values, string $key, string $default): string
    {
        $value = $values[$key] ?? $default;
        if (!is_string($value)) {
            throw new \InvalidArgumentException('Invalid naming configuration.');
        }
        return $value;
    }

    /** @param array<mixed> $values */
    private function boolSetting(array $values, string $key): bool
    {
        $value = $values[$key] ?? true;
        if (!is_bool($value)) {
            throw new \InvalidArgumentException('Invalid promotion configuration.');
        }
        return $value;
    }

    /** @param array<string, mixed> $values
     *  @return array<mixed>
     */
    private function section(array $values, string $key): array
    {
        $section = $values[$key] ?? [];
        if (!is_array($section)) {
            throw new \InvalidArgumentException('Invalid naming configuration.');
        }
        return $section;
    }

    /** @param array<mixed> $values
     *  @return array<string, string>
     */
    private function dictionaryValues(array $values): array
    {
        $result = [];
        foreach ($values as $key => $value) {
            if (!is_string($key)) {
                throw new \InvalidArgumentException('Dictionary keys must be strings.');
            }
            if (!is_string($value)) {
                throw new \InvalidArgumentException('Dictionary values must be strings.');
            }
            if ($key === '') {
                throw new \InvalidArgumentException('Dictionary keys cannot be empty.');
            }
            if (strlen($key) > 4096) {
                throw new \InvalidArgumentException('Dictionary key exceeds maximum length.');
            }
            // Reject keys containing control characters, quotes, semicolons, or other dangerous characters
            if (preg_match('/[\x00-\x1F\x7F\'"`;]/', $key) === 1) {
                throw new \InvalidArgumentException('Dictionary key contains invalid characters.');
            }
            $result[$key] = $value;
        }
        return $result;
    }
}
