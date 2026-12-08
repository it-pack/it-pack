<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Factory;

use Closure;
use InvalidArgumentException;
use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantIt\Contract\Reporting\ExecutionRecorderInterface;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScopeInterface;
use ItPack\DisenchantItCommand\Adapter\DetectionRecorder;
use ItPack\DisenchantItCommand\Contract\NamingDisenchanterFactoryInterface;
use ItPack\DisenchantItCommand\Contract\PromotionDisenchanterFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ScopedDisenchanterFactoryInterface;

final readonly class DetectionDisenchanterFactory implements
    ScopedDisenchanterFactoryInterface,
    PromotionDisenchanterFactoryInterface,
    NamingDisenchanterFactoryInterface
{
    public const int DEFAULT_LIMIT = 10000;

    public const int MAX_LIMIT = 100000;

    /** @var ?Closure(string): void */
    private ?Closure $health;

    /** @var Closure(string): bool */
    private Closure $deliveryGuard;

    /** @param ?Closure(string): void $health */
    public function __construct(
        private ?ExecutionRecorderInterface $recorder = null,
        ?Closure $health = null,
        private int $limit = self::DEFAULT_LIMIT,
    ) {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('Invalid recorder delivery limit.');
        }
        $state = new DeliveryState();
        $this->deliveryGuard = $this->createDeliveryGuard($state);
        $this->health = $this->createHealthHandler($health, $state);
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
        $recorder = $this->recorder instanceof ExecutionRecorderInterface
            ? new DetectionRecorder($this->recorder, $this->limit, $this->health, $this->deliveryGuard) : null;
        return new DisenchanterFactory($recorder)->buildWithPromotion($scope, $flagSets, $backedEnums);
    }

    public function buildWithNaming(DisenchantScopeInterface $scope, array $values): DisenchanterInterface
    {
        $recorder = $this->recorder instanceof ExecutionRecorderInterface
            ? new DetectionRecorder($this->recorder, $this->limit, $this->health, $this->deliveryGuard) : null;
        return new DisenchanterFactory($recorder)->buildWithNaming($scope, $values);
    }

    private function createDeliveryGuard(DeliveryState $state): Closure
    {
        return static function (string $action) use ($state): bool {
            if ($action === 'leave') {
                $state->delivering = false;
                $state->reentryReported = false;
                return true;
            }
            if ($action === 'notice') {
                if ($state->reentryReported) {
                    return false;
                }
                $state->reentryReported = true;
                return true;
            }
            if ($state->delivering) {
                return false;
            }
            $state->delivering = true;
            return true;
        };
    }

    /** @param ?Closure(string): void $health */
    private function createHealthHandler(?Closure $health, DeliveryState $state): ?Closure
    {
        if ($health instanceof Closure) {
            return static function (string $code) use ($health, $state): void {
                if ($state->reporting) {
                    DetectionRecorder::fallback($code);
                    return;
                }
                $state->reporting = true;
                try {
                    $health($code);
                } finally {
                    $state->reporting = false;
                }
            };
        }
        return null;
    }
}

final class DeliveryState
{
    public bool $reporting = false;

    public bool $delivering = false;

    public bool $reentryReported = false;
}
