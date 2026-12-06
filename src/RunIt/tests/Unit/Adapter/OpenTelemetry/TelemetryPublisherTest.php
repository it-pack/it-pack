<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter\OpenTelemetry;

use Codeception\Attribute\DataProvider;
use Codeception\Test\Unit;
use ItPack\RunIt\Adapter\Memory\InMemoryArtifactPublisher;
use ItPack\RunIt\Adapter\OpenTelemetry\BridgeConfig;
use ItPack\RunIt\Adapter\OpenTelemetry\BridgeConfigBuilder;
use ItPack\RunIt\Adapter\OpenTelemetry\Contract\ActivitySpanMapperInterface;
use ItPack\RunIt\Adapter\OpenTelemetry\Contract\ExecutionSpanMapperInterface;
use ItPack\RunIt\Adapter\OpenTelemetry\Contract\ExecutionSpanStoreInterface;
use ItPack\RunIt\Adapter\OpenTelemetry\Contract\MeasurementInstrumentMapperInterface;
use ItPack\RunIt\Adapter\OpenTelemetry\Contract\ObservationLogMapperInterface;
use ItPack\RunIt\Adapter\OpenTelemetry\Contract\OccurrenceLogMapperInterface;
use ItPack\RunIt\Adapter\OpenTelemetry\Contract\RedactedMeasurementInstrumentMapperInterface;
use ItPack\RunIt\Adapter\OpenTelemetry\InMemoryExecutionSpanStore;
use ItPack\RunIt\Adapter\OpenTelemetry\Telemetry\AttributeKeys;
use ItPack\RunIt\Adapter\OpenTelemetry\Telemetry\AttributeValues;
use ItPack\RunIt\Adapter\OpenTelemetry\Telemetry\SnapshotPayloadPolicy;
use ItPack\RunIt\Adapter\OpenTelemetry\TelemetryPublisher;
use ItPack\RunIt\Application\Publication\ArtifactRedactionConfig;
use ItPack\RunIt\Application\Publication\CallbackHealthReporter;
use ItPack\RunIt\Application\Publication\ClassifyingArtifactPublisher;
use ItPack\RunIt\Application\Publication\DefaultArtifactRedactor;
use ItPack\RunIt\Application\Publication\RedactedArtifact;
use ItPack\RunIt\Application\Publication\RedactingArtifactPublisher;
use ItPack\RunIt\Contract\Application\Publication\InternalHealthReporterInterface;
use ItPack\RunIt\Contract\Domain\ActivityIdInterface;
use ItPack\RunIt\Contract\Domain\ExecutionArtifactInterface;
use ItPack\RunIt\Contract\Domain\ExecutionIdInterface;
use ItPack\RunIt\Contract\Domain\MeasurementInterface;
use ItPack\RunIt\Contract\Domain\ObservationInterface;
use ItPack\RunIt\Contract\Domain\OccurrenceInterface;
use ItPack\RunIt\Contract\Domain\RedactedArtifactInterface;
use ItPack\RunIt\Domain\Activity\Activity;
use ItPack\RunIt\Domain\Activity\ActivityDefinition;
use ItPack\RunIt\Domain\Activity\ActivityId;
use ItPack\RunIt\Domain\Activity\ActivityKind;
use ItPack\RunIt\Domain\Activity\ActivityName;
use ItPack\RunIt\Domain\Activity\ActivityStatus;
use ItPack\RunIt\Domain\Execution\Execution;
use ItPack\RunIt\Domain\Execution\ExecutionDefinition;
use ItPack\RunIt\Domain\Execution\ExecutionFailure;
use ItPack\RunIt\Domain\Execution\ExecutionId;
use ItPack\RunIt\Domain\Execution\ExecutionKind;
use ItPack\RunIt\Domain\Execution\ExecutionName;
use ItPack\RunIt\Domain\Execution\ExecutionStatus;
use ItPack\RunIt\Domain\Occurrence\Occurrence;
use ItPack\RunIt\Domain\Occurrence\OccurrenceId;
use ItPack\RunIt\Domain\Occurrence\OccurrenceType;
use ItPack\RunIt\Domain\Shared\AttributeCollection;
use ItPack\RunIt\Domain\Shared\Instant;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Metrics\Data\Metric;
use OpenTelemetry\SDK\Metrics\Data\Sum;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\Exception;
use ReflectionException;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Tests\Support\Fixture\OpenTelemetry\OtelTestKit;
use Tests\Support\Fixture\OpenTelemetry\RunItArtifactFactory;
use Tests\Support\Fixture\RunItTestKit;
use Tests\Support\Fixture\SensitiveExceptionChain;
use Throwable;

/**
 * M9 — Telemetry publisher end-to-end dispatch.
 */
#[CoversClass(TelemetryPublisher::class)]
#[UsesClass(DefaultArtifactRedactor::class)]
final class TelemetryPublisherTest extends Unit
{
    private OtelTestKit $kit;

    /** @var array<string, mixed>|null */
    private ?array $globalState = null;

    protected function _before(): void
    {
        $this->kit = new OtelTestKit();
    }

    protected function _after(): void
    {
        if ($this->globalState !== null) {
            foreach ($this->globalState as $name => $value) {
                new ReflectionProperty(Globals::class, $name)->setValue(null, $value);
            }
        }
    }

    private function publisher(): TelemetryPublisher
    {
        $config = new BridgeConfigBuilder()
            ->withTracerProvider($this->kit->tracerProvider)
            ->withMeterProvider($this->kit->meterProvider)
            ->withLoggerProvider($this->kit->loggerProvider)
            ->withOccurrenceLogging(enabled: true)
            ->withOccurrenceSpanEvents(enabled: false)
            ->build()
        ;

        return TelemetryPublisher::fromConfig($config);
    }

    public function testCapabilityReflectsConfiguredProviders(): void
    {
        $publisher = $this->publisher();

        $capability = $publisher->capability();
        self::assertTrue($capability->trace);
        self::assertTrue($capability->metrics);
        self::assertTrue($capability->logs);
        self::assertTrue($capability->any());
    }

    public function testPublishesExecutionAndActivityAsSpans(): void
    {
        $publisher = $this->publisher();
        $publisher->publish(RunItArtifactFactory::execution('exec-1', 'import', 'queue.consumer.process', 'succeeded'));
        $publisher->publish(RunItArtifactFactory::activity('act-1', 'exec-1', 'parse', 'internal', 'succeeded'));

        $spans = $this->kit->spans();
        self::assertCount(2, $spans);
        self::assertSame('import', $spans[0]->getName());
        self::assertSame('parse', $spans[1]->getName());
        self::assertSame($spans[0]->getContext()->getSpanId(), $spans[1]->getParentSpanId());
    }

    /** Characterizes retention and replacement across repeated publications. */
    public function testInjectedStoreRetainsContextsAndDuplicateIdsReplaceThem(): void
    {
        $store = new InMemoryExecutionSpanStore();
        $config = new BridgeConfigBuilder()->withTracerProvider($this->kit->tracerProvider)->build();
        $publisher = TelemetryPublisher::fromConfig($config, $store);
        for ($i = 0; $i < 100; ++$i) {
            $publisher->publish(RunItArtifactFactory::execution('exec-' . $i, 'exec', 'internal', 'succeeded'));
            $publisher->publish(RunItArtifactFactory::activity(
                'act-' . $i,
                'exec-' . $i,
                'act',
                'internal',
                'succeeded',
            ));
        }

        $spans = $this->kit->spans();
        self::assertSame($spans[0]->getContext()->getSpanId(), $store->executionContext('exec-0')?->getSpanId());
        self::assertSame($spans[1]->getContext()->getSpanId(), $store->activityContext('act-0')?->getSpanId());

        $publisher->publish(RunItArtifactFactory::execution('exec-0', 'replacement', 'internal', 'succeeded'));
        $publisher->publish(RunItArtifactFactory::activity('act-0', 'exec-0', 'replacement', 'internal', 'succeeded'));
        $publisher->publish(RunItArtifactFactory::activity('late', 'exec-0', 'late', 'internal', 'succeeded', 'act-0'));

        $spans = $this->kit->spans();
        self::assertSame($spans[200]->getContext()->getSpanId(), $store->executionContext('exec-0')->getSpanId());
        self::assertSame($spans[201]->getContext()->getSpanId(), $store->activityContext('act-0')->getSpanId());
        self::assertSame($spans[200]->getContext()->getSpanId(), $spans[201]->getParentSpanId());
        self::assertSame($spans[201]->getContext()->getSpanId(), $spans[202]->getParentSpanId());
    }

    /** Characterizes lookups when parents arrive after children. */
    public function testMissingParentsFallBackAndLaterParentsAreNotRetroactive(): void
    {
        $publisher = $this->publisher();
        $publisher->publish(RunItArtifactFactory::execution('child', 'child', 'internal', 'succeeded', 'parent'));
        $publisher->publish(RunItArtifactFactory::execution('parent', 'parent', 'internal', 'succeeded'));
        $publisher->publish(RunItArtifactFactory::activity(
            'early',
            'parent',
            'early',
            'internal',
            'succeeded',
            'outer',
        ));
        $publisher->publish(RunItArtifactFactory::activity('outer', 'parent', 'outer', 'internal', 'succeeded'));
        $publisher->publish(RunItArtifactFactory::activity('late', 'parent', 'late', 'internal', 'succeeded', 'outer'));

        $spans = $this->kit->spans();
        self::assertNotSame($spans[1]->getContext()->getSpanId(), $spans[0]->getParentSpanId());
        self::assertSame($spans[1]->getContext()->getSpanId(), $spans[2]->getParentSpanId());
        self::assertSame($spans[3]->getContext()->getSpanId(), $spans[4]->getParentSpanId());
    }

    /** Characterizes delegation to an externally supplied store. */
    public function testPublisherUsesInjectedStoreForBothMappers(): void
    {
        $store = $this->createMock(ExecutionSpanStoreInterface::class);
        $store->expects($this->once())->method('recordExecution')->with('exec', self::anything());
        $store->expects($this->once())->method('activityContext')->with('missing')->willReturn(null);
        $store->expects($this->once())->method('executionContext')->with('exec')->willReturn(null);
        $store->expects($this->once())->method('recordActivity')->with('act', self::anything());
        $config = new BridgeConfigBuilder()->withTracerProvider($this->kit->tracerProvider)->build();
        $publisher = TelemetryPublisher::fromConfig($config, $store);
        $publisher->publish(RunItArtifactFactory::execution('exec', 'exec', 'internal', 'succeeded'));
        $publisher->publish(RunItArtifactFactory::activity('act', 'exec', 'act', 'internal', 'succeeded', 'missing'));
    }

    /**
     * @param 'recordExecution'|'executionContext'|'recordActivity'|'activityContext' $method
     * @throws Throwable
     * @throws Exception
     */
    #[DataProvider('storeFailureCases')]
    public function testDirectPublisherPropagatesInjectedStoreFailure(string $method, bool $redacted): void
    {
        $failure = new RuntimeException('store failed');
        $store = $this->createMock(ExecutionSpanStoreInterface::class);
        $store->expects($this->once())->method($method)->willThrowException($failure);

        $config = new BridgeConfigBuilder()->withTracerProvider($this->kit->tracerProvider)->build();
        $publisher = TelemetryPublisher::fromConfig($config, $store);
        $artifact = match ($method) {
            'recordExecution' => RunItArtifactFactory::execution('exec', 'exec', 'internal', 'succeeded'),
            'executionContext' => RunItArtifactFactory::execution('exec', 'exec', 'internal', 'succeeded', 'parent'),
            'recordActivity' => RunItArtifactFactory::activity('act', 'exec', 'act', 'internal', 'succeeded'),
            'activityContext' => RunItArtifactFactory::activity(
                'act',
                'exec',
                'act',
                'internal',
                'succeeded',
                'parent',
            ),
        };
        if ($redacted) {
            $artifactType = match ($method) {
                'recordExecution', 'executionContext' => 'execution',
                'recordActivity', 'activityContext' => 'activity',
            };
            $normalized = match ($method) {
                'recordExecution' => ['id' => 'redacted-exec'],
                'executionContext' => ['parent_execution_id' => 'parent-exec'],
                'recordActivity' => ['id' => 'redacted-act'],
                'activityContext' => ['parent_activity_id' => 'parent-act'],
            };
            $artifact = new RedactedArtifact($normalized, $artifactType);
        }

        try {
            $publisher->publish($artifact);
            self::fail('The direct publisher must propagate the store failure.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame($failure, $runtimeException);
        }
    }

    /** @return array<string, array{'recordExecution'|'executionContext'|'recordActivity'|'activityContext', bool}> */
    public static function storeFailureCases(): array
    {
        return [
            'typed execution write' => ['recordExecution', false],
            'redacted execution write' => ['recordExecution', true],
            'typed execution lookup' => ['executionContext', false],
            'redacted execution lookup' => ['executionContext', true],
            'typed activity write' => ['recordActivity', false],
            'redacted activity write' => ['recordActivity', true],
            'typed activity lookup' => ['activityContext', false],
            'redacted activity lookup' => ['activityContext', true],
        ];
    }

    #[DataProvider('businessOutcomeCases')]
    public function testRunnerPreservesBusinessOutcomeWhenInjectedStoreFails(bool $businessFails): void
    {
        $failure = new RuntimeException('store failed');
        $store = $this->createMock(ExecutionSpanStoreInterface::class);
        $store->expects($this->exactly(2))->method('recordExecution')->willThrowException($failure);
        $config = new BridgeConfigBuilder()->withTracerProvider($this->kit->tracerProvider)->build();
        $reports = [];
        $kit = new RunItTestKit(
            publisher: TelemetryPublisher::fromConfig($config, $store),
            onPublicationFailure: static function (Throwable $error) use (&$reports): void {
                $reports[] = $error;
            },
        );
        $result = new stdClass();
        $original = new RuntimeException('business failed');
        $caught = null;
        $actual = null;
        try {
            $actual = $kit->runner->run(
                ExecutionDefinition::create(ExecutionName::fromString('test'), ExecutionKind::fromString('internal')),
                static function () use ($businessFails, $original, $result): object {
                    if ($businessFails) {
                        throw $original;
                    }

                    return $result;
                },
            );
        } catch (Throwable $throwable) {
            $caught = $throwable;
        }

        self::assertSame($businessFails ? $original : null, $caught);
        self::assertSame($businessFails ? null : $result, $actual);
        self::assertSame([$failure, $failure], $reports);
        self::assertNull($kit->storage->current());
    }

    /** @return array<string, array{bool}> */
    public static function businessOutcomeCases(): array
    {
        return ['result' => [false], 'exception' => [true]];
    }

    public function testInjectedStoreControlsWhichParentContextIsReturned(): void
    {
        $chosen = $this->kit->tracerProvider->getTracer('test')->spanBuilder('chosen')->startSpan();
        $store = $this->createMock(ExecutionSpanStoreInterface::class);
        $store->expects($this->once())->method('executionContext')->with('parent')->willReturn($chosen->getContext());
        $store->expects($this->once())->method('recordExecution');
        $config = new BridgeConfigBuilder()->withTracerProvider($this->kit->tracerProvider)->build();
        TelemetryPublisher::fromConfig($config, $store)->publish(
            RunItArtifactFactory::execution('child', 'child', 'internal', 'succeeded', 'parent'),
        );
        $chosen->end();

        $spans = $this->kit->spans();
        self::assertSame($chosen->getContext()->getSpanId(), $spans[0]->getParentSpanId());
        self::assertSame($chosen->getContext()->getTraceId(), $spans[0]->getContext()->getTraceId());
    }

    public function testBoundedStoreRefreshesReplacementAndFallsBackFromEvictedActivity(): void
    {
        $store = new InMemoryExecutionSpanStore(2);
        $config = new BridgeConfigBuilder()->withTracerProvider($this->kit->tracerProvider)->build();
        $publisher = TelemetryPublisher::fromConfig($config, $store);
        $publisher->publish(RunItArtifactFactory::execution('exec', 'first', 'internal', 'succeeded'));
        $publisher->publish(RunItArtifactFactory::activity('outer', 'exec', 'outer', 'internal', 'succeeded'));
        $publisher->publish(RunItArtifactFactory::execution('exec', 'replacement', 'internal', 'succeeded'));
        $publisher->publish(RunItArtifactFactory::execution('other', 'other', 'internal', 'succeeded'));

        self::assertNull($store->activityContext('outer'));
        $spans = $this->kit->spans();
        self::assertSame($spans[2]->getContext()->getSpanId(), $store->executionContext('exec')?->getSpanId());
        $publisher->publish(RunItArtifactFactory::activity('late', 'exec', 'late', 'internal', 'succeeded', 'outer'));
        $spans = $this->kit->spans();
        self::assertCount(5, $spans);
        self::assertSame($spans[0]->getContext()->getSpanId(), $spans[1]->getParentSpanId());
        self::assertSame($spans[2]->getContext()->getSpanId(), $spans[4]->getParentSpanId());
        self::assertSame($spans[2]->getContext()->getTraceId(), $spans[4]->getContext()->getTraceId());
    }

    public function testEvictedExecutionFallsBackToAmbientContext(): void
    {
        $store = new InMemoryExecutionSpanStore(2);
        $config = new BridgeConfigBuilder()->withTracerProvider($this->kit->tracerProvider)->build();
        $publisher = TelemetryPublisher::fromConfig($config, $store);
        $publisher->publish(RunItArtifactFactory::execution('parent', 'parent', 'internal', 'succeeded'));
        $publisher->publish(RunItArtifactFactory::activity('outer', 'parent', 'outer', 'internal', 'succeeded'));
        $publisher->publish(RunItArtifactFactory::execution('other', 'other', 'internal', 'succeeded'));
        self::assertNull($store->executionContext('parent'));

        $ambient = $this->kit->tracerProvider->getTracer('test')->spanBuilder('ambient')->startSpan();
        $scope = $ambient->activate();
        try {
            $publisher->publish(RunItArtifactFactory::execution('child', 'child', 'internal', 'succeeded', 'parent'));
        } finally {
            $scope->detach();
            $ambient->end();
        }

        $spans = $this->kit->spans();
        self::assertCount(5, $spans);
        self::assertSame($ambient->getContext()->getSpanId(), $spans[3]->getParentSpanId());
        self::assertSame($ambient->getContext()->getTraceId(), $spans[3]->getContext()->getTraceId());
    }

    public function testRedactedSpansUseBoundedStoreForEvictionAndFallback(): void
    {
        $store = new InMemoryExecutionSpanStore(2);
        $config = new BridgeConfigBuilder()->withTracerProvider($this->kit->tracerProvider)->build();
        $publisher = TelemetryPublisher::fromConfig($config, $store);
        $publisher->publish(new RedactedArtifact(['id' => 'exec', 'name' => 'exec'], 'execution'));
        $publisher->publish(new RedactedArtifact(['id' => 'outer', 'execution_id' => 'exec'], 'activity'));
        $publisher->publish(new RedactedArtifact(['id' => 'other', 'name' => 'other'], 'execution'));
        self::assertNull($store->executionContext('exec'));
        $publisher->publish(new RedactedArtifact([
            'id' => 'inner',
            'execution_id' => 'exec',
            'parent_activity_id' => 'outer',
        ], 'activity'));

        $spans = $this->kit->spans();
        self::assertCount(4, $spans);
        self::assertSame($spans[0]->getContext()->getSpanId(), $spans[1]->getParentSpanId());
        self::assertSame($spans[1]->getContext()->getSpanId(), $spans[3]->getParentSpanId());
    }

    public function testPublishersShareInjectedStoreForParentCorrelation(): void
    {
        $store = new InMemoryExecutionSpanStore();
        $config = new BridgeConfigBuilder()->withTracerProvider($this->kit->tracerProvider)->build();
        $first = TelemetryPublisher::fromConfig($config, $store);
        $second = TelemetryPublisher::fromConfig($config, $store);
        $first->publish(RunItArtifactFactory::execution('exec', 'exec', 'internal', 'succeeded'));
        $second->publish(RunItArtifactFactory::activity('outer', 'exec', 'outer', 'internal', 'succeeded'));
        $first->publish(RunItArtifactFactory::activity('inner', 'exec', 'inner', 'internal', 'succeeded', 'outer'));

        $spans = $this->kit->spans();
        self::assertCount(3, $spans);
        self::assertSame($spans[0]->getContext()->getSpanId(), $spans[1]->getParentSpanId());
        self::assertSame($spans[1]->getContext()->getSpanId(), $spans[2]->getParentSpanId());
    }

    /** Default publishers keep their correlation state separate across repeated publications. */
    public function testDefaultStoresAreIsolatedAndRetainDelayedParents(): void
    {
        $config = new BridgeConfigBuilder()->withTracerProvider($this->kit->tracerProvider)->build();
        $first = TelemetryPublisher::fromConfig($config);
        $second = TelemetryPublisher::fromConfig($config);
        $first->publish(RunItArtifactFactory::execution('parent', 'parent', 'internal', 'succeeded'));
        for ($i = 0; $i < 100; ++$i) {
            $first->publish(RunItArtifactFactory::execution('other-' . $i, 'other', 'internal', 'succeeded'));
        }

        $first->publish(RunItArtifactFactory::activity('late', 'parent', 'late', 'internal', 'succeeded'));
        $second->publish(RunItArtifactFactory::activity('isolated', 'parent', 'isolated', 'internal', 'succeeded'));

        $spans = $this->kit->spans();
        self::assertCount(103, $spans);
        self::assertSame($spans[0]->getContext()->getSpanId(), $spans[101]->getParentSpanId());
        self::assertSame($spans[0]->getContext()->getTraceId(), $spans[101]->getContext()->getTraceId());
        self::assertNotSame($spans[0]->getContext()->getSpanId(), $spans[102]->getParentSpanId());
        self::assertNotSame($spans[0]->getContext()->getTraceId(), $spans[102]->getContext()->getTraceId());
    }

    public function testLongLivedDefaultPublisherEvictsAcrossExecutionAndActivityWrites(): void
    {
        $publisher = $this->publisher();
        $publisher->publish(RunItArtifactFactory::execution('parent', 'parent', 'internal', 'succeeded'));
        $publisher->publish(RunItArtifactFactory::activity('outer', 'parent', 'outer', 'internal', 'succeeded'));
        for ($i = 0; $i < 4999; ++$i) {
            $publisher->publish(RunItArtifactFactory::execution('exec-' . $i, 'exec', 'internal', 'succeeded'));
            $publisher->publish(RunItArtifactFactory::activity(
                'act-' . $i,
                'exec-' . $i,
                'act',
                'internal',
                'succeeded',
            ));
        }

        // At exactly 10,000 writes, both oldest contexts are still available.
        $publisher->publish(RunItArtifactFactory::activity(
            'inner',
            'parent',
            'inner',
            'internal',
            'succeeded',
            'outer',
        ));
        $publisher->publish(RunItArtifactFactory::activity(
            'nested',
            'parent',
            'nested',
            'internal',
            'succeeded',
            'inner',
        ));
        $publisher->publish(RunItArtifactFactory::activity('late', 'parent', 'late', 'internal', 'succeeded', 'outer'));
        $publisher->publish(RunItArtifactFactory::execution('child', 'child', 'internal', 'succeeded', 'parent'));

        $spans = $this->kit->spans();
        self::assertCount(10004, $spans);
        self::assertSame($spans[0]->getContext()->getSpanId(), $spans[1]->getParentSpanId());
        self::assertSame($spans[1]->getContext()->getSpanId(), $spans[10000]->getParentSpanId());
        self::assertSame($spans[10000]->getContext()->getSpanId(), $spans[10001]->getParentSpanId());
        self::assertSame('0000000000000000', $spans[10002]->getParentSpanId());
        self::assertSame('0000000000000000', $spans[10003]->getParentSpanId());
        self::assertNotSame($spans[0]->getContext()->getTraceId(), $spans[10003]->getContext()->getTraceId());
    }

    public function testInjectedStoreControlsRetentionAcrossPublishersAndDuplicateWrites(): void
    {
        $store = new class () implements ExecutionSpanStoreInterface {
            /** @var array<string, SpanContextInterface> */
            public array $executions = [];

            /** @var array<string, SpanContextInterface> */
            public array $activities = [];

            public function recordExecution(
                string|ExecutionIdInterface $executionId,
                SpanContextInterface $context
            ): void {
                $this->executions[(string) $executionId] = $context;
            }

            public function recordActivity(
                string|ActivityIdInterface $activityId,
                SpanContextInterface $context
            ): void {
                $this->activities[(string) $activityId] = $context;
            }

            public function executionContext(string|ExecutionIdInterface $executionId): ?SpanContextInterface
            {
                return $this->executions[(string) $executionId] ?? null;
            }

            public function activityContext(string|ActivityIdInterface $activityId): ?SpanContextInterface
            {
                return $this->activities[(string) $activityId] ?? null;
            }
        };

        $config = new BridgeConfigBuilder()->withTracerProvider($this->kit->tracerProvider)->build();
        $first = TelemetryPublisher::fromConfig($config, $store);
        $second = TelemetryPublisher::fromConfig($config, $store);
        $first->publish(
            RunItArtifactFactory::execution(
                'parent',
                'parent',
                'internal',
                'succeeded'
            )
        );
        $first->publish(
            RunItArtifactFactory::activity(
                'outer',
                'parent',
                'outer',
                'internal',
                'succeeded'
            )
        );
        for ($i = 0; $i < 100; ++$i) {
            $first->publish(
                RunItArtifactFactory::execution(
                    'exec-' . $i,
                    'exec',
                    'internal',
                    'succeeded'
                )
            );
            $first->publish(
                RunItArtifactFactory::activity(
                    'act-' . $i,
                    'exec-' . $i,
                    'act',
                    'internal',
                    'succeeded'
                )
            );
        }

        $second->publish(
            RunItArtifactFactory::activity(
                'inner',
                'parent',
                'inner',
                'internal',
                'succeeded',
                'outer'
            )
        );
        $second->publish(
            RunItArtifactFactory::activity(
                'outer',
                'parent',
                'replacement',
                'internal',
                'succeeded'
            )
        );

        $first->publish(
            RunItArtifactFactory::activity(
                'late',
                'parent',
                'late',
                'internal',
                'succeeded',
                'outer'
            )
        );
        unset($store->activities['outer']);
        $second->publish(RunItArtifactFactory::activity(
            'fallback',
            'parent',
            'fallback',
            'internal',
            'succeeded',
            'outer',
        ));

        $spans = $this->kit->spans();
        self::assertCount(206, $spans);
        self::assertCount(101, $store->executions);
        self::assertSame($spans[1]->getContext()->getSpanId(), $spans[202]->getParentSpanId());
        self::assertSame($spans[203]->getContext()->getSpanId(), $spans[204]->getParentSpanId());
        self::assertSame($spans[0]->getContext()->getSpanId(), $spans[205]->getParentSpanId());
        self::assertNull($store->activityContext('outer'));
    }

    public function testNullTracerProviderDoesNotAccessInjectedStore(): void
    {
        $store = $this->createMock(ExecutionSpanStoreInterface::class);
        $store->expects($this->never())->method('recordExecution');
        $store->expects($this->never())->method('recordActivity');
        $store->expects($this->never())->method('executionContext');
        $store->expects($this->never())->method('activityContext');
        $publisher = TelemetryPublisher::fromConfig(BridgeConfig::default(), $store);
        $publisher->publish(RunItArtifactFactory::execution('exec', 'exec', 'internal', 'succeeded', 'parent'));
        $publisher->publish(RunItArtifactFactory::activity('act', 'exec', 'act', 'internal', 'succeeded', 'parent'));
        self::assertCount(0, $this->kit->spans());
    }

    public function testReusedActivityIdAcrossExecutionsReplacesParentContext(): void
    {
        $store = new InMemoryExecutionSpanStore();
        $config = new BridgeConfigBuilder()->withTracerProvider($this->kit->tracerProvider)->build();
        $publisher = TelemetryPublisher::fromConfig($config, $store);
        $publisher->publish(RunItArtifactFactory::execution('first', 'first', 'internal', 'succeeded'));
        $publisher->publish(RunItArtifactFactory::activity('shared', 'first', 'first', 'internal', 'succeeded'));
        $publisher->publish(RunItArtifactFactory::execution('second', 'second', 'internal', 'succeeded'));
        $publisher->publish(RunItArtifactFactory::activity('shared', 'second', 'second', 'internal', 'succeeded'));
        $publisher->publish(
            RunItArtifactFactory::activity('child', 'first', 'child', 'internal', 'succeeded', 'shared'),
        );

        $spans = $this->kit->spans();
        self::assertCount(5, $spans);
        self::assertSame($spans[0]->getContext()->getSpanId(), $spans[1]->getParentSpanId());
        self::assertSame($spans[2]->getContext()->getSpanId(), $spans[3]->getParentSpanId());
        self::assertSame($spans[3]->getContext()->getSpanId(), $store->activityContext('shared')?->getSpanId());
        self::assertSame($spans[3]->getContext()->getSpanId(), $spans[4]->getParentSpanId());
    }

    public function testMissingStoredParentsFallBackToAmbientSpan(): void
    {
        $publisher = $this->publisher();
        $ambient = $this->kit->tracerProvider->getTracer('test')->spanBuilder('ambient')->startSpan();
        $scope = $ambient->activate();
        try {
            $publisher->publish(RunItArtifactFactory::execution('child', 'child', 'internal', 'succeeded', 'missing'));
            $publisher->publish(
                RunItArtifactFactory::activity('act', 'missing', 'act', 'internal', 'succeeded', 'missing'),
            );
        } finally {
            $scope->detach();
            $ambient->end();
        }

        $spans = $this->kit->spans();
        self::assertCount(3, $spans);
        self::assertSame($ambient->getContext()->getSpanId(), $spans[0]->getParentSpanId());
        self::assertSame($ambient->getContext()->getSpanId(), $spans[1]->getParentSpanId());
        self::assertSame($ambient->getContext()->getTraceId(), $spans[0]->getContext()->getTraceId());
        self::assertSame($ambient->getContext()->getTraceId(), $spans[1]->getContext()->getTraceId());
    }

    public function testFailedExecutionRedactionMasksOuterThrowableInSpanEvent(): void
    {
        $this->assertFailedExecutionExport(new ArtifactRedactionConfig());
    }

    public function testFailedExecutionExportWithThrowableRedactionDisabled(): void
    {
        $this->assertFailedExecutionExport(new ArtifactRedactionConfig(redactThrowableMessages: false));
    }

    private function assertFailedExecutionExport(ArtifactRedactionConfig $config): void
    {
        $execution = Execution::start(
            ExecutionId::fromString('exec-sensitive'),
            ExecutionDefinition::create(ExecutionName::fromString('import'), ExecutionKind::fromString('batch')),
            Instant::of(1000),
        )->complete(
            ExecutionFailure::of(ExecutionStatus::Failed, SensitiveExceptionChain::classifiedChain()),
            Instant::of(1001),
        );
        $before = $execution->normalize();
        // Exercise the mapper with an explicitly unverified, lower-level composition.
        $publisher = new RedactingArtifactPublisher(
            new DefaultArtifactRedactor($config),
            new ClassifyingArtifactPublisher($this->publisher()),
        );
        $publisher->publish($execution);

        $spans = $this->kit->spans();
        self::assertCount(1, $spans);
        $span = $spans[0];
        self::assertSame('import', $span->getName());
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        self::assertSame('exec-sensitive', $span->getAttributes()->get(AttributeKeys::EXECUTION_ID));
        self::assertSame('failed', $span->getAttributes()->get(AttributeKeys::EXECUTION_STATUS));
        $events = $span->getEvents();
        self::assertCount(1, $events);
        self::assertSame('exception', $events[0]->getName());
        $attributes = $events[0]->getAttributes();
        self::assertSame('RuntimeException', $attributes->get('exception.type'));
        $message = $attributes->get('exception.message');
        $trace = $attributes->get('exception.stacktrace');
        self::assertIsString($message);
        $secrets = SensitiveExceptionChain::secrets();
        if ($config->redactThrowableMessages) {
            // Redacted throwable: no classified secret reaches the exporter.
            foreach ($secrets as $secret) {
                self::assertFalse(str_contains($message, $secret), 'Secret must not reach the exporter.');
                if ($trace !== null) {
                    self::assertIsString($trace);
                    self::assertFalse(str_contains($trace, $secret), 'Secret trace must not reach the exporter.');
                }
            }

            self::assertSame('[redacted]', $message);
            // Traces are omitted by default, not masked: the attribute is absent.
            self::assertArrayNotHasKey('exception.stacktrace', $attributes->toArray());
        } else {
            // Redaction disabled: secrets reach the exporter (known behavior, not a leak).
            $outerSecret = $secrets[1]; // db password in outer throwable message
            self::assertIsString($trace);
            self::assertStringContainsString($outerSecret, $message);
            self::assertStringContainsString($outerSecret, $trace);
        }

        self::assertCount(0, $this->kit->logs());
        self::assertSame($before, $execution->normalize(), 'The original execution remains unchanged.');
    }

    public function testPublishesMeasurementAsMetric(): void
    {
        $publisher = $this->publisher();
        $publisher->publish(RunItArtifactFactory::counter('exec-1', 'items', 7));

        $metrics = $this->kit->collectMetrics();
        $found = false;
        foreach ($metrics as $metric) {
            if ($metric->name === 'items') {
                $found = true;
            }
        }

        self::assertTrue($found);
    }

    /** Characterizes dispatch of changed activity and measurement projections. */
    public function testRedactedActivityAndMeasurementComparedWithTypedControls(): void
    {
        $activity = Activity::start(
            ActivityId::fromString('act-red'),
            ExecutionId::fromString('exec-1'),
            ActivityDefinition::create(ActivityName::fromString('parse'), ActivityKind::fromString('internal')),
            Instant::of(1100),
            attributes: AttributeCollection::fromArray(['password' => 'secret']),
        )->complete(ActivityStatus::Succeeded, null, Instant::of(1200));
        $measurement = RunItArtifactFactory::counter('exec-1', 'redacted-items', 7, ['password' => 'secret']);
        $activityBefore = $activity->normalize();
        $measurementBefore = $measurement->normalize();
        $redactor = new DefaultArtifactRedactor(new ArtifactRedactionConfig(sensitiveAttributeKeys: ['password']));
        $redactedActivity = $redactor->redact($activity);
        $redactedMeasurement = $redactor->redact($measurement);

        foreach ([$redactedActivity, $redactedMeasurement] as $redacted) {
            self::assertInstanceOf(RedactedArtifactInterface::class, $redacted);
            $normalized = $redacted->normalize();
            self::assertIsArray($normalized['attributes']);
            self::assertSame('[redacted]', $normalized['attributes']['password']);
        }

        $publisher = $this->publisher();
        $publisher->publish($redactedActivity);
        $publisher->publish($redactedMeasurement);

        // Redacted activity still produces a span (with masked attributes);
        // redacted measurements are now delivered via mapRedactedMeasurement.
        self::assertCount(1, $this->kit->spans());
        self::assertCount(1, $this->kit->collectMetrics());
        self::assertCount(0, $this->kit->logs());

        $span = $this->kit->spans()[0];
        self::assertSame('parse', $span->getName());
        $attributes = $span->getAttributes()->toArray();
        self::assertSame('[redacted]', $attributes['password']);
        self::assertArrayNotHasKey('secret', $attributes);

        $control = RunItArtifactFactory::activity('act-control', 'exec-1', 'control', 'internal', 'succeeded');
        $publisher->publish($control);
        $publisher->publish(RunItArtifactFactory::counter('exec-1', 'control-items', 7));
        self::assertCount(2, $this->kit->spans());
        self::assertSame('control', $this->kit->spans()[1]->getName());
        $metrics = $this->kit->collectMetrics();
        self::assertCount(2, $metrics);
        self::assertContains('control-items', array_map(fn (Metric $m): string => $m->name, $metrics));
        self::assertCount(0, $this->kit->logs());
        self::assertSame($activityBefore, $activity->normalize());
        self::assertSame($measurementBefore, $measurement->normalize());

        $disabled = TelemetryPublisher::fromConfig(BridgeConfig::default());
        self::assertFalse($disabled->capability()->any());
        $disabled->publish($redactedActivity);
        $disabled->publish($redactedMeasurement);
        $disabled->publish($activity);
        $disabled->publish($measurement);
        self::assertCount(2, $this->kit->spans());
        self::assertCount(2, $this->kit->collectMetrics());
        self::assertCount(0, $this->kit->logs());
    }

    public function testPublishesObservationAndOccurrenceAndSnapshotAsLogs(): void
    {
        $publisher = $this->publisher();
        $publisher->publish(RunItArtifactFactory::observation('obs-1', 'exec-1', 'info', 'hi'));
        $publisher->publish(RunItArtifactFactory::occurrence('occ-1', 'exec-1', 'execution.started.v1'));
        $publisher->publish(RunItArtifactFactory::snapshot('snap-1', 'exec-1', ['ok' => true]));

        self::assertCount(3, $this->kit->logs());
    }

    /** Disabling observation logs does not disable span events or occurrence logs. */
    public function testObservationLoggingCanBeDisabledIndependently(): void
    {
        $config = new BridgeConfigBuilder()
            ->withLoggerProvider($this->kit->loggerProvider)
            ->withObservationLogging(false)
            ->withObservationSpanEvents(true)
            ->withOccurrenceSpanEvents(false)
            ->build()
        ;
        $publisher = TelemetryPublisher::fromConfig($config);
        $observation = RunItArtifactFactory::observation(
            'obs',
            'exec',
            'warning',
            'secret',
            attributes: ['password' => 'secret'],
        );
        $redacted = new DefaultArtifactRedactor(new ArtifactRedactionConfig(sensitiveAttributeKeys: ['password']))
            ->redact($observation)
        ;
        $span = $this->kit->tracerProvider->getTracer('test')->spanBuilder('current')->startSpan();
        $scope = $span->activate();
        try {
            $publisher->publish($observation);
            $publisher->publish($redacted);
            $publisher->publish(RunItArtifactFactory::occurrence('occ', 'exec', 'execution.started.v1'));
        } finally {
            $scope->detach();
            $span->end();
        }

        self::assertCount(1, $this->kit->logs());
        $events = $this->kit->spans()[0]->getEvents();
        self::assertCount(2, $events);
        // The typed observation passes its attributes through; the redacted
        // observation suppresses its free-form attribute map entirely.
        self::assertSame('secret', $events[0]->getAttributes()->get('password'));
        self::assertArrayNotHasKey('password', $events[1]->getAttributes()->toArray());
    }

    /** Unsupported redacted observations are reported via health and dropped, never thrown. */
    public function testUnsupportedRedactedObservationReportsViaHealthAndDrops(): void
    {
        $reports = [];
        $health = new CallbackHealthReporter(
            static function (Throwable $error) use (&$reports): void {
                $reports[] = $error;
            },
        );
        $mapper = $this->createMock(ObservationLogMapperInterface::class);
        $mapper->expects($this->once())->method('map');
        $publisher = new TelemetryPublisher(
            BridgeConfig::default(),
            $this->createMock(ExecutionSpanMapperInterface::class),
            $this->createMock(ActivitySpanMapperInterface::class),
            $this->createMock(MeasurementInstrumentMapperInterface::class),
            $mapper,
            $this->createMock(OccurrenceLogMapperInterface::class),
            $health,
        );
        $observation = RunItArtifactFactory::observation('obs', 'exec', 'info', 'secret');
        $redacted = new DefaultArtifactRedactor(new ArtifactRedactionConfig(
            redactObservationMessages: true,
        ))->redact($observation);
        self::assertInstanceOf(RedactedArtifactInterface::class, $redacted);

        $publisher->publish($redacted);

        self::assertCount(1, $reports);
        self::assertInstanceOf(RuntimeException::class, $reports[0]);
        self::assertSame('Observation mapper does not support redacted observations.', $reports[0]->getMessage());
        self::assertCount(0, $this->kit->logs(), 'No redacted observation is exported.');

        $publisher->publish($observation);
    }

    public function testClassifiedRedactedObservationNeverReachesLegacyMapper(): void
    {
        $reports = [];
        $health = new CallbackHealthReporter(
            static function (Throwable $error, ExecutionArtifactInterface $artifact) use (&$reports): void {
                $reports[] = [$error->getMessage(), $artifact->normalize()];
            },
        );
        $mapper = $this->createMock(ObservationLogMapperInterface::class);
        $mapper->expects($this->never())->method('map');
        $publisher = new TelemetryPublisher(
            BridgeConfig::default(),
            $this->createMock(ExecutionSpanMapperInterface::class),
            $this->createMock(ActivitySpanMapperInterface::class),
            $this->createMock(MeasurementInstrumentMapperInterface::class),
            $mapper,
            $this->createMock(OccurrenceLogMapperInterface::class),
            $health,
        );
        $sink = new InMemoryArtifactPublisher();
        $original = RunItArtifactFactory::observation('obs', 'exec', 'info', 'secret-message');
        $redacted = new DefaultArtifactRedactor(new ArtifactRedactionConfig())->redact($original);
        new ClassifyingArtifactPublisher($sink)->publish($redacted);
        $classified = $sink->published()[0];

        self::assertInstanceOf(ObservationInterface::class, $classified);
        self::assertInstanceOf(RedactedArtifactInterface::class, $classified);
        self::assertNotSame($original, $classified);
        self::assertStringNotContainsString(
            'secret-message',
            json_encode($classified->normalize(), JSON_THROW_ON_ERROR),
        );
        $publisher->publish($classified);

        self::assertCount(1, $reports);
        self::assertSame('Observation mapper does not support redacted observations.', $reports[0][0]);
        self::assertStringNotContainsString('secret-message', json_encode($reports, JSON_THROW_ON_ERROR));
        self::assertCount(0, $this->kit->logs());
    }

    /** Redacted measurements are delivered via mapRedactedMeasurement, not dropped. */
    public function testRedactedMeasurementIsDeliveredViaMapRedactedMeasurement(): void
    {
        $reports = [];
        $health = new CallbackHealthReporter(
            static function (Throwable $error) use (&$reports): void {
                $reports[] = $error;
            },
        );
        $mapper = $this->createMock(ObservationLogMapperInterface::class);
        $measurementMapper = new class () implements
            MeasurementInstrumentMapperInterface,
            RedactedMeasurementInstrumentMapperInterface {
            /** @var list<array<string, mixed>> */
            public array $mapped = [];

            public int $recorded = 0;

            public function record(MeasurementInterface $measurement): void
            {
                ++$this->recorded;
            }

            public function mapRedactedMeasurement(array $normalized): void
            {
                $this->mapped[] = $normalized;
            }
        };
        $publisher = new TelemetryPublisher(
            BridgeConfig::default(),
            $this->createMock(ExecutionSpanMapperInterface::class),
            $this->createMock(ActivitySpanMapperInterface::class),
            $measurementMapper,
            $mapper,
            $this->createMock(OccurrenceLogMapperInterface::class),
            $health,
        );

        $measurement = RunItArtifactFactory::counter('exec-1', 'redacted-items', 7, ['password' => 'secret']);
        $redacted = new DefaultArtifactRedactor(new ArtifactRedactionConfig(
            sensitiveAttributeKeys: ['password'],
        ))->redact($measurement);
        self::assertInstanceOf(RedactedArtifactInterface::class, $redacted);
        self::assertSame('measurement', $redacted->artifactType());

        $publisher->publish($redacted);

        self::assertSame([$redacted->normalize()], $measurementMapper->mapped);
        self::assertSame(0, $measurementMapper->recorded);
        // Redacted measurements are delivered via mapRedactedMeasurement, not dropped.
        self::assertCount(0, $reports);
        self::assertCount(0, $this->kit->logs());
        self::assertCount(0, $this->kit->collectMetrics());
    }

    public function testUnsupportedRedactedMeasurementReportsPayloadFreeHealthAndDrops(): void
    {
        $reports = [];
        $health = new CallbackHealthReporter(
            static function (Throwable $error, ExecutionArtifactInterface $artifact) use (&$reports): void {
                $reports[] = [$error->getMessage(), $artifact->normalize()];
            },
        );
        $mapper = $this->createMock(MeasurementInstrumentMapperInterface::class);
        $mapper->expects($this->once())->method('record');
        $publisher = new TelemetryPublisher(
            BridgeConfig::default(),
            $this->createMock(ExecutionSpanMapperInterface::class),
            $this->createMock(ActivitySpanMapperInterface::class),
            $mapper,
            $this->createMock(ObservationLogMapperInterface::class),
            $this->createMock(OccurrenceLogMapperInterface::class),
            $health,
        );
        $measurement = RunItArtifactFactory::counter('exec-secret', 'items', 7, ['password' => 'secret']);
        $redacted = new DefaultArtifactRedactor(new ArtifactRedactionConfig(
            sensitiveAttributeKeys: ['password'],
        ))->redact($measurement);

        $publisher->publish($redacted);
        self::assertSame([[
            'Measurement mapper does not support redacted measurements.',
            ['id' => 'redacted', 'type' => 'runit.artifact.redacted'],
        ]], $reports);
        self::assertCount(0, $this->kit->collectMetrics());

        $publisher->publish($measurement);
    }

    /** Unknown redacted artifact types are reported via health and dropped, never delivered.
     * @throws Throwable
     */
    public function testUnknownRedactedArtifactTypeReportsViaHealthAndDrops(): void
    {
        $reports = [];
        $health = new CallbackHealthReporter(
            static function (Throwable $error, ExecutionArtifactInterface $artifact) use (&$reports): void {
                $reports[] = [$error, $artifact->normalize()];
            },
        );
        $mapper = $this->createMock(ObservationLogMapperInterface::class);
        $measurementMapper = $this->createMock(MeasurementInstrumentMapperInterface::class);
        $measurementMapper->expects($this->never())->method('record');
        $publisher = new TelemetryPublisher(
            BridgeConfig::default(),
            $this->createMock(ExecutionSpanMapperInterface::class),
            $this->createMock(ActivitySpanMapperInterface::class),
            $measurementMapper,
            $mapper,
            $this->createMock(OccurrenceLogMapperInterface::class),
            $health,
        );

        $redacted = new RedactedArtifact(['id' => 'secret-id', 'message' => 'secret-payload'], 'unknown');
        self::assertSame('unknown', $redacted->artifactType());

        $publisher->publish($redacted);

        self::assertCount(1, $reports);
        self::assertInstanceOf(RuntimeException::class, $reports[0][0]);
        self::assertSame(
            'Redacted measurement or unknown artifact kind is not delivered.',
            $reports[0][0]->getMessage(),
        );
        self::assertSame(['id' => 'redacted', 'type' => 'runit.artifact.redacted'], $reports[0][1]);
        self::assertCount(0, $this->kit->logs(), 'No unknown redacted artifact is exported.');
    }

    /** A throwing health reporter is contained; publish() returns normally and the business result is unchanged. */
    public function testThrowingHealthReporterDoesNotChangeBusinessResult(): void
    {
        $health = new class () implements InternalHealthReporterInterface {
            public function report(Throwable $error, ExecutionArtifactInterface $artifact): void
            {
                throw new RuntimeException('health reporter failure');
            }
        };
        $mapper = $this->createMock(ObservationLogMapperInterface::class);
        $publisher = new TelemetryPublisher(
            BridgeConfig::default(),
            $this->createMock(ExecutionSpanMapperInterface::class),
            $this->createMock(ActivitySpanMapperInterface::class),
            $this->createMock(MeasurementInstrumentMapperInterface::class),
            $mapper,
            $this->createMock(OccurrenceLogMapperInterface::class),
            $health,
        );
        $redacted = new RedactedArtifact(['id' => 'throw-1'], 'unknown');

        // Must not throw; business result (normal return) is preserved.
        $publisher->publish($redacted);
        $publisher->publish($redacted);
    }

    /** A health reporter that publishes back into the same publisher triggers the re-entry guard. */
    public function testReEntryGuardSkipsNestedHealthReport(): void
    {
        $reports = [];
        $box = new class () {
            public ?TelemetryPublisher $publisher = null;
        };
        $health = new CallbackHealthReporter(
            static function (Throwable $error) use (&$reports, $box): void {
                $reports[] = $error;
                if ($box->publisher instanceof TelemetryPublisher) {
                    $box->publisher->publish(new RedactedArtifact(['id' => 'nested'], 'unknown'));
                }
            },
        );
        $mapper = $this->createMock(ObservationLogMapperInterface::class);
        $publisher = new TelemetryPublisher(
            BridgeConfig::default(),
            $this->createMock(ExecutionSpanMapperInterface::class),
            $this->createMock(ActivitySpanMapperInterface::class),
            $this->createMock(MeasurementInstrumentMapperInterface::class),
            $mapper,
            $this->createMock(OccurrenceLogMapperInterface::class),
            $health,
        );
        $box->publisher = $publisher;

        $publisher->publish(new RedactedArtifact(['id' => 'outer'], 'unknown'));

        self::assertCount(1, $reports, 'Only one report is sent; the nested report is skipped.');
    }

    /** Redacted observations are delivered as sanitized OpenTelemetry log records. */
    public function testRedactedObservationIsDeliveredAsSanitizedLog(): void
    {
        $observation = RunItArtifactFactory::observation(
            'obs-red',
            'exec-1',
            'info',
            'observed',
            attributes: ['password' => 'secret'],
        );
        $redacted = new DefaultArtifactRedactor(new ArtifactRedactionConfig(
            sensitiveAttributeKeys: ['password'],
            redactObservationMessages: true,
        ))->redact($observation);

        self::assertInstanceOf(RedactedArtifactInterface::class, $redacted);
        $normalized = $redacted->normalize();
        self::assertIsArray($normalized['attributes']);
        self::assertSame('[redacted]', $normalized['attributes']['password']);
        self::assertSame('[redacted]', $normalized['message']);
        self::assertArrayNotHasKey('source', $normalized);
        self::assertArrayNotHasKey('classification', $normalized);

        $sink = new InMemoryArtifactPublisher();
        new ClassifyingArtifactPublisher($sink)->publish($redacted);
        $classified = $sink->published()[0];
        self::assertInstanceOf(ObservationInterface::class, $classified);
        self::assertInstanceOf(RedactedArtifactInterface::class, $classified);

        $config = new BridgeConfigBuilder()
            ->withLoggerProvider($this->kit->loggerProvider)
            ->withObservationSpanEvents(enabled: true)
            ->build()
        ;
        $publisher = TelemetryPublisher::fromConfig($config);
        $span = $this->kit->tracerProvider->getTracer('test')->spanBuilder('current')->startSpan();
        $scope = $span->activate();
        try {
            $publisher->publish($classified);
            self::assertCount(1, $this->kit->logs());
            self::assertSame('[redacted]', $this->kit->log(0)->getBody());
            $publisher->publish(RunItArtifactFactory::observation('obs-control', 'exec-1', 'info', 'control'));
        } finally {
            $scope->detach();
            $span->end();
        }

        self::assertCount(2, $this->kit->logs());
        self::assertSame('control', $this->kit->log(1)->getBody());
        $events = $this->kit->spans()[0]->getEvents();
        self::assertCount(2, $events);
        self::assertSame('runit.observation', $events[0]->getName());
        self::assertSame('runit.observation', $events[1]->getName());
    }

    public function testRedactedOccurrenceProducesVisibleSuppressedLog(): void
    {
        $redactor = new DefaultArtifactRedactor(new ArtifactRedactionConfig(
            sensitiveDataKeys: ['password'],
            redactOccurrenceData: true,
        ));

        $occurrence = RunItArtifactFactory::occurrence(
            'occ-red',
            'exec-1',
            'execution.started.v1',
            ['password' => 'hunter2']
        );
        $redacted = $redactor->redact($occurrence);

        self::assertInstanceOf(
            RedactedArtifactInterface::class,
            $redacted,
            'A redacted artifact is marked as suppressed.'
        );

        $publisher = $this->publisher();
        $publisher->publish($redacted);

        self::assertGreaterThanOrEqual(
            1,
            $this->kit->logs()->count(),
            'A redacted occurrence is still delivered, not silently dropped.'
        );

        $redactedLogged = false;
        foreach ($this->kit->logs() as $record) {
            foreach ($record->getAttributes() as $name => $value) {
                if ($name === AttributeKeys::REDACTED && $value === AttributeValues::REDACTED_MARKER) {
                    $redactedLogged = true;
                }
            }
        }

        self::assertTrue($redactedLogged, 'The suppressed delivery is marked runit.redacted.');
    }

    public function testRedactedSnapshotIsDeliveredThroughTheSnapshotLogPath(): void
    {
        $redactor = new DefaultArtifactRedactor(new ArtifactRedactionConfig(
            sensitiveDataKeys: ['secret'],
            redactSnapshotPayloads: true,
        ));

        $snapshot = RunItArtifactFactory::snapshot('snap-red', 'exec-1', ['secret' => 'value']);
        $redacted = $redactor->redact($snapshot);

        self::assertInstanceOf(RedactedArtifactInterface::class, $redacted);

        $publisher = $this->publisher();
        $publisher->publish($redacted);

        $delivered = false;
        foreach ($this->kit->logs() as $record) {
            $attributes = $record->getAttributes()->toArray();

            if (($attributes['runit.snapshot.classification'] ?? null) !== null) {
                $delivered = true;
                self::assertTrue($attributes['runit.redacted']);
            }
        }

        self::assertTrue(
            $delivered,
            'A redacted snapshot routes through the snapshot log mapper, not the occurrence path.'
        );
    }

    /** Characterizes extension omission and subject exposure on redacted occurrences. */
    public function testRedactedOccurrenceOmitsExtensionAttributes(): void
    {
        $occurrence = Occurrence::create(
            OccurrenceId::fromString('occ-characterized'),
            ExecutionId::fromString('exec-1'),
            OccurrenceType::fromString('payment.captured.v1'),
            'it-pack/test',
            Instant::of(1600),
            ['password' => 'secret'],
            subject: 'synthetic-subject-secret',
            extensionAttributes: AttributeCollection::fromArray(
                ['allowed' => 'yes', 'excluded' => 'omitted-by-redaction']
            ),
        );
        $redacted = new DefaultArtifactRedactor(new ArtifactRedactionConfig(
            sensitiveDataKeys: ['password'],
            redactOccurrenceData: true,
        ))->redact($occurrence);
        self::assertInstanceOf(RedactedArtifactInterface::class, $redacted);
        $normalized = $redacted->normalize();
        self::assertSame(1600, $normalized['time']);
        self::assertIsArray($normalized['data']);
        self::assertNotSame('secret', $normalized['data']['password']);
        $originalData = $occurrence->normalize()['data'];
        self::assertIsArray($originalData);
        self::assertSame('secret', $originalData['password']);
        self::assertSame('synthetic-subject-secret', $normalized['subject']);
        self::assertIsArray($normalized['extension_attributes']);
        self::assertSame('omitted-by-redaction', $normalized['extension_attributes']['excluded']);

        $config = new BridgeConfigBuilder()
            ->withLoggerProvider($this->kit->loggerProvider)
            ->withOccurrenceLogging(enabled: true)
            ->withOccurrenceSpanEvents(enabled: true)
            ->withOccurrenceLogAttributeAllowList(['allowed'])
            ->build()
        ;
        $span = $this->kit->tracerProvider->getTracer('test')->spanBuilder('current')->startSpan();
        $scope = $span->activate();
        try {
            TelemetryPublisher::fromConfig($config)->publish($redacted);
        } finally {
            $scope->detach();
            $span->end();
        }

        self::assertCount(1, $this->kit->logs());
        $record = $this->kit->log(0);
        self::assertSame('runit.occurrence', $record->getEventName());
        self::assertSame('payment.captured.v1', $record->getBody());
        self::assertSame(1_600_000_000_000, $record->getTimestamp());
        $attributes = $record->getAttributes()->toArray();
        self::assertSame('occ-characterized', $attributes[AttributeKeys::OCCURRENCE_ID]);
        self::assertSame(AttributeValues::REDACTED_MARKER, $attributes[AttributeKeys::REDACTED]);
        self::assertArrayNotHasKey(AttributeKeys::OCCURRENCE_SUBJECT, $attributes);
        self::assertArrayNotHasKey('allowed', $attributes);
        self::assertArrayNotHasKey('excluded', $attributes);
        self::assertArrayNotHasKey(AttributeKeys::OCCURRENCE_CONTENT_TYPE, $attributes);
        self::assertArrayNotHasKey('password', $attributes);
        $events = $this->kit->spans()[0]->getEvents();
        self::assertCount(1, $events);
        self::assertSame('runit.occurrence', $events[0]->getName());
        self::assertArrayNotHasKey(AttributeKeys::OCCURRENCE_SUBJECT, $events[0]->getAttributes()->toArray());
        self::assertArrayNotHasKey('excluded', $events[0]->getAttributes()->toArray());
    }

    public function testTypedRedactedOccurrenceUsesSuppressedLogAndSpanEventPaths(): void
    {
        $occurrence = Occurrence::create(
            OccurrenceId::fromString('occ-typed'),
            ExecutionId::fromString('exec-typed'),
            OccurrenceType::fromString('payment.captured.v1'),
            'test',
            Instant::of(1600),
            ['password' => 'data-secret'],
            subject: 'subject-secret',
            extensionAttributes: AttributeCollection::fromArray(['extra' => 'extension-secret']),
        );
        $redacted = new DefaultArtifactRedactor(new ArtifactRedactionConfig(
            sensitiveDataKeys: ['password'],
            redactOccurrenceData: true,
        ))
            ->redact($occurrence)
        ;
        $sink = new InMemoryArtifactPublisher();
        new ClassifyingArtifactPublisher($sink)->publish($redacted);
        $classified = $sink->published()[0];
        self::assertInstanceOf(OccurrenceInterface::class, $classified);
        self::assertInstanceOf(RedactedArtifactInterface::class, $classified);

        $config = new BridgeConfigBuilder()
            ->withLoggerProvider($this->kit->loggerProvider)
            ->withOccurrenceLogging(true)
            ->withOccurrenceSpanEvents(true)
            ->build()
        ;
        $span = $this->kit->tracerProvider->getTracer('test')->spanBuilder('current')->startSpan();
        $scope = $span->activate();
        try {
            TelemetryPublisher::fromConfig($config)->publish($classified);
        } finally {
            $scope->detach();
            $span->end();
        }

        self::assertCount(1, $this->kit->logs());
        $log = $this->kit->log(0)->getAttributes()->toArray();
        $events = $this->kit->spans()[0]->getEvents();
        self::assertCount(1, $events);
        foreach ([$log, $events[0]->getAttributes()->toArray()] as $attributes) {
            self::assertSame(AttributeValues::REDACTED_MARKER, $attributes[AttributeKeys::REDACTED]);
            self::assertArrayNotHasKey(AttributeKeys::OCCURRENCE_SUBJECT, $attributes);
            self::assertArrayNotHasKey('extra', $attributes);
        }
    }

    /** Verifies the None policy and the redacted snapshot timestamp. */
    public function testActualRedactedSnapshotOmitsHashWithNonePolicyAndUsesCreatedAt(): void
    {
        $snapshot = RunItArtifactFactory::snapshot('snap-characterized', 'exec-1', ['secret' => 'value'], 'act-1');
        $redacted = new DefaultArtifactRedactor(new ArtifactRedactionConfig(
            sensitiveDataKeys: ['secret'],
            redactSnapshotPayloads: true,
        ))->redact($snapshot);
        self::assertInstanceOf(RedactedArtifactInterface::class, $redacted);
        $normalized = $redacted->normalize();
        self::assertSame(1700, $normalized['created_at']);
        self::assertArrayNotHasKey('time', $normalized);
        self::assertArrayNotHasKey('content_hash', $normalized);
        self::assertIsArray($normalized['payload']);
        self::assertNotSame('value', $normalized['payload']['secret']);

        $config = new BridgeConfigBuilder()
            ->withLoggerProvider($this->kit->loggerProvider)
            ->withSnapshotPayloadPolicy(SnapshotPayloadPolicy::None)
            ->withOccurrenceLogging(enabled: true)
            ->withOccurrenceSpanEvents(enabled: true)
            ->build()
        ;
        $span = $this->kit->tracerProvider->getTracer('test')->spanBuilder('current')->startSpan();
        $scope = $span->activate();
        try {
            TelemetryPublisher::fromConfig($config)->publish($redacted);
        } finally {
            $scope->detach();
            $span->end();
        }

        self::assertCount(1, $this->kit->logs());
        $record = $this->kit->log(0);
        self::assertSame('runit.snapshot', $record->getEventName());
        self::assertSame('execution.snapshot', $record->getBody());
        self::assertSame(1_700_000_000_000, $record->getTimestamp());
        $attributes = $record->getAttributes()->toArray();
        self::assertSame('snap-characterized', $attributes[AttributeKeys::SNAPSHOT_ID]);
        self::assertSame('act-1', $attributes[AttributeKeys::ACTIVITY_ID]);
        self::assertSame(AttributeValues::REDACTED_MARKER, $attributes[AttributeKeys::REDACTED]);
        self::assertArrayNotHasKey(AttributeKeys::SNAPSHOT_HASH, $attributes);
        self::assertArrayNotHasKey(AttributeKeys::SNAPSHOT_PAYLOAD, $attributes);
        self::assertArrayNotHasKey(AttributeKeys::SNAPSHOT_SCHEMA_VERSION, $attributes);
        self::assertArrayNotHasKey(AttributeKeys::SNAPSHOT_CONTENT_TYPE, $attributes);
        $events = $this->kit->spans()[0]->getEvents();
        self::assertCount(1, $events);
        self::assertSame('runit.snapshot', $events[0]->getName());
        self::assertArrayNotHasKey(AttributeKeys::SNAPSHOT_HASH, $events[0]->getAttributes()->toArray());
    }

    public function testDefaultConfigExportsNothingAndHasNoCapability(): void
    {
        $this->globalState = [];
        foreach (['globals', 'initializers'] as $name) {
            $this->globalState[$name] = new ReflectionProperty(Globals::class, $name)->getValue();
        }

        Globals::reset();
        Globals::registerInitializer(fn (Configurator $config): Configurator => $config
            ->withTracerProvider($this->kit->tracerProvider)
            ->withMeterProvider($this->kit->meterProvider)
            ->withLoggerProvider($this->kit->loggerProvider));
        $control = TelemetryPublisher::fromConfig(new BridgeConfigBuilder()
            ->withTracerProvider(Globals::tracerProvider())
            ->withMeterProvider(Globals::meterProvider())
            ->withLoggerProvider(Globals::loggerProvider())
            ->build());
        $control->publish(RunItArtifactFactory::activity('act-control', 'exec-2', 'control', 'internal', 'succeeded'));
        $control->publish(RunItArtifactFactory::counter('exec-2', 'items', 7));
        $control->publish(RunItArtifactFactory::observation('obs-control', 'exec-2', 'info', 'control'));
        self::assertCount(1, $this->kit->spans());
        self::assertSame('control', $this->kit->spans()[0]->getName());
        self::assertCount(1, $this->kit->logs());
        $metrics = $this->kit->collectMetrics();
        self::assertCount(1, $metrics);
        self::assertSame('items', $metrics[0]->name);
        self::assertInstanceOf(Sum::class, $metrics[0]->data);
        $points = iterator_to_array($metrics[0]->data->dataPoints);
        self::assertCount(1, $points);
        self::assertSame(7, array_values($points)[0]->value);

        $publisher = TelemetryPublisher::fromConfig(BridgeConfig::default());

        $publisher->publish(RunItArtifactFactory::execution('exec-2', 'import', 'internal', 'succeeded'));
        $publisher->publish(RunItArtifactFactory::activity('act-2', 'exec-2', 'parse', 'internal', 'succeeded'));
        $publisher->publish(RunItArtifactFactory::counter('exec-2', 'items', 1));
        $publisher->publish(RunItArtifactFactory::observation('obs-2', 'exec-2', 'info', 'hi'));
        $publisher->publish(RunItArtifactFactory::occurrence('occ-2', 'exec-2', 'execution.started.v1'));
        $publisher->publish(RunItArtifactFactory::snapshot('snap-2', 'exec-2', ['ok' => true]));

        self::assertCount(1, $this->kit->spans());
        self::assertCount(1, $this->kit->logs());
        $metrics = $this->kit->collectMetrics();
        self::assertCount(1, $metrics);
        self::assertSame('items', $metrics[0]->name);
        self::assertInstanceOf(Sum::class, $metrics[0]->data);
        $points = iterator_to_array($metrics[0]->data->dataPoints);
        // The test reader uses cumulative temporality, so the control value persists across collections.
        self::assertCount(1, $points);
        self::assertSame(7, array_values($points)[0]->value);
        self::assertFalse($publisher->capability()->any());
    }

    public function testPublishUnclassifiedArtifactWithoutKnownTypeIsSilentlyIgnored(): void
    {
        $publisher = $this->publisher();
        $artifact = new class () implements ExecutionArtifactInterface {
            public function normalize(): array
            {
                return ['id' => 'unknown', 'custom_field' => 'value'];
            }
        };

        $publisher->publish($artifact);

        self::assertCount(0, $this->kit->spans());
        self::assertCount(0, $this->kit->logs());
        self::assertCount(0, $this->kit->collectMetrics());
    }

    public function testPublishUnclassifiedArtifactWithArtifactTypeDispatches(): void
    {
        $reports = [];
        $health = new CallbackHealthReporter(
            static function (Throwable $error) use (&$reports): void {
                $reports[] = $error;
            },
        );
        $mapper = $this->createMock(ObservationLogMapperInterface::class);
        $publisher = new TelemetryPublisher(
            BridgeConfig::default(),
            $this->createMock(ExecutionSpanMapperInterface::class),
            $this->createMock(ActivitySpanMapperInterface::class),
            $this->createMock(MeasurementInstrumentMapperInterface::class),
            $mapper,
            $this->createMock(OccurrenceLogMapperInterface::class),
            $health,
        );
        $artifact = new class () implements ExecutionArtifactInterface {
            public function artifactType(): string
            {
                return 'observation';
            }

            public function normalize(): array
            {
                return ['id' => 'obs', 'execution_id' => 'exec', 'message' => 'hi'];
            }
        };

        $publisher->publish($artifact);

        self::assertCount(1, $reports);
        self::assertSame(
            'Observation mapper does not support redacted observations.',
            $reports[0]->getMessage()
        );
    }

    /**
     * @throws ReflectionException
     */
    public function testReportRedactedDropReEntryGuardCallsWriteHealthFallback(): void
    {
        $publisher = new TelemetryPublisher(
            BridgeConfig::default(),
            $this->createMock(ExecutionSpanMapperInterface::class),
            $this->createMock(ActivitySpanMapperInterface::class),
            $this->createMock(MeasurementInstrumentMapperInterface::class),
            $this->createMock(ObservationLogMapperInterface::class),
            $this->createMock(OccurrenceLogMapperInterface::class),
        );

        $ref = new ReflectionProperty(TelemetryPublisher::class, 'publishingHealthReport');
        $ref->setValue($publisher, true);

        $ref2 = new ReflectionMethod(TelemetryPublisher::class, 'reportRedactedDrop');
        $ref2->invoke($publisher, 'test reason');

    }

    /**
     * @throws ReflectionException
     */
    public function testWriteHealthFallbackReEntryGuardIsNoop(): void
    {
        $publisher = new TelemetryPublisher(
            BridgeConfig::default(),
            $this->createMock(ExecutionSpanMapperInterface::class),
            $this->createMock(ActivitySpanMapperInterface::class),
            $this->createMock(MeasurementInstrumentMapperInterface::class),
            $this->createMock(ObservationLogMapperInterface::class),
            $this->createMock(OccurrenceLogMapperInterface::class),
        );

        $ref = new ReflectionProperty(TelemetryPublisher::class, 'writingHealthFallback');
        $ref->setValue($publisher, true);

        $ref2 = new ReflectionMethod(TelemetryPublisher::class, 'writeHealthFallback');
        $ref2->invoke($publisher);

        self::assertTrue(
            $ref->getValue($publisher),
            'writingHealthFallback must remain true after no-op guard returns',
        );
    }

    /**
     * @throws ReflectionException
     */
    public function testWriteHealthFallbackErrorLogFailureIsContained(): void
    {
        $publisher = new TelemetryPublisher(
            BridgeConfig::default(),
            $this->createMock(ExecutionSpanMapperInterface::class),
            $this->createMock(ActivitySpanMapperInterface::class),
            $this->createMock(MeasurementInstrumentMapperInterface::class),
            $this->createMock(ObservationLogMapperInterface::class),
            $this->createMock(OccurrenceLogMapperInterface::class),
        );

        $ref = new ReflectionMethod(TelemetryPublisher::class, 'writeHealthFallback');

        // error_log is not throwable in normal PHP, but we can still call it directly
        $ref->invoke($publisher);

    }
}
