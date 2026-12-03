<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use InvalidArgumentException;
use ItPack\DisenchantIt\Contract\Reporting\ExecutionRecorderInterface;
use ItPack\DisenchantIt\ValueObject\Execution\DisenchantOccurrence;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScope;
use ItPack\DisenchantItCommand\Adapter\DetectionRecorder;
use ItPack\DisenchantItCommand\Factory\DetectionDisenchanterFactory;
use ItPack\DisenchantItCommand\SDK\ApplicationFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(DetectionRecorder::class)]
#[CoversClass(DetectionDisenchanterFactory::class)]
final class DetectionRecorderTest extends TestCase
{
    public function testOnlySafeDetectionCountsAreDeliveredAndOverflowIsSeparate(): void
    {
        $delegate = $this->createMock(ExecutionRecorderInterface::class);
        $delegate->expects($this->once())->method('record')->with(self::callback(
            static fn (DisenchantOccurrence $a): bool => $a->payload === ['count' => 2],
        ));
        $health = [];
        $recorder = new DetectionRecorder($delegate, 1, static function (string $code) use (&$health): void {
            $health[] = $code;
        });
        $recorder->record(new DisenchantOccurrence('other', ['source' => 'secret']));
        $recorder->record(new DisenchantOccurrence('disenchant.it.magic_value.detected.v1', ['count' => 'secret']));
        $recorder->record(new DisenchantOccurrence('disenchant.it.magic_value.detected.v1', [
            'count' => 2, 'source' => 'secret',
        ]));
        $recorder->record(new DisenchantOccurrence('disenchant.it.magic_value.detected.v1', ['count' => 3]));
        $recorder->record(new DisenchantOccurrence('disenchant.it.magic_value.detected.v1', ['count' => 4]));
        self::assertSame(['recording_truncated'], $health);
    }

    public function testDeliveryAndHealthFailuresDoNotAlterDetectionAndBudgetResets(): void
    {
        $delegate = $this->createMock(ExecutionRecorderInterface::class);
        $delegate->expects($this->exactly(2))->method('record')->willThrowException(new RuntimeException('secret'));
        $health = [];
        $factory = new DetectionDisenchanterFactory($delegate, static function (string $code) use (&$health): never {
            $health[] = $code;
            throw new RuntimeException('secret');
        }, 1);
        $scope = new DisenchantScope();
        $source = '<?php class Example { public function value(): string { return "example"; } }';
        $first = $factory->buildWithScope($scope);
        $firstResult = $first->detect($source);
        self::assertEquals($firstResult, $first->detect($source));
        self::assertEquals($firstResult, $factory->buildWithScope($scope)->detect($source));
        self::assertSame(['recording_delivery_failed', 'recording_truncated', 'recording_delivery_failed'], $health);
    }

    public function testHealthReentryIsIsolated(): void
    {
        $delegate = self::createStub(ExecutionRecorderInterface::class);
        $artifact = new DisenchantOccurrence('disenchant.it.magic_value.detected.v1', ['count' => 1]);
        $calls = 0;
        $recorder = null;
        $recorder = new DetectionRecorder($delegate, 1, static function () use (&$calls, &$recorder, $artifact): void {
            ++$calls;
            if ($recorder instanceof DetectionRecorder) {
                $recorder->record($artifact);
            }
        });
        $recorder->record($artifact);
        $recorder->record($artifact);
        self::assertSame(1, $calls);
    }

    public function testApplicationRejectsInvalidLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ApplicationFactory(recorderLimit: 0);
    }

    public function testHealthReentryAcrossDetectionsUsesSharedGuard(): void
    {
        $delegate = $this->createMock(ExecutionRecorderInterface::class);
        $delegate->method('record')->willThrowException(new RuntimeException('secret'));
        $factory = null;
        $calls = 0;
        $factory = new DetectionDisenchanterFactory($delegate, static function () use (&$factory, &$calls): void {
            ++$calls;
            if ($factory instanceof DetectionDisenchanterFactory) {
                $factory->buildWithScope(new DisenchantScope())->detect('<?php');
            }
        });
        $factory->buildWithScope(new DisenchantScope())->detect('<?php');
        self::assertSame(1, $calls);
    }

    public function testDelegateReentryAcrossDetectorsIsSuppressedAndResets(): void
    {
        $source = '<?php class Example { public function value(): string { return "secret_value"; } }';
        $scope = new DisenchantScope();
        $expected = new DetectionDisenchanterFactory()->buildWithScope($scope)->detect($source);
        $delegate = $this->createMock(ExecutionRecorderInterface::class);
        $state = new class () {
            public ?DetectionDisenchanterFactory $factory = null;
        };
        $nested = [];
        $health = [];
        $delegate->expects($this->exactly(2))->method('record')->willReturnCallback(
            static function (DisenchantOccurrence $artifact) use ($state, &$nested, $source, $scope): void {
                self::assertSame(['count' => 1], $artifact->payload);
                if ($state->factory instanceof DetectionDisenchanterFactory) {
                    $nested[] = $state->factory->buildWithScope($scope)->detect($source);
                    $nested[] = $state->factory->buildWithScope($scope)->detect($source);
                }
            },
        );
        $factory = new DetectionDisenchanterFactory($delegate, static function (string $code) use (&$health): void {
            $health[] = $code;
        });
        $state->factory = $factory;
        $first = $factory->buildWithScope($scope)->detect($source);
        $second = $factory->buildWithScope($scope)->detect($source);

        self::assertEquals($expected, $first);
        self::assertEquals($expected, $second);
        self::assertCount(4, $nested);
        self::assertEquals([$expected, $expected, $expected, $expected], $nested);
        self::assertSame(['recording_reentrant', 'recording_reentrant'], $health);
    }

    public function testDirectRecorderRejectsInvalidLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DetectionRecorder(self::createStub(ExecutionRecorderInterface::class), 0);
    }

    public function testArtifactTruncationAndPublicationFailureAreDistinctFromScan(): void
    {
        $delegate = $this->createMock(ExecutionRecorderInterface::class);
        $delegate->expects($this->once())->method('record')->willThrowException(new RuntimeException('secret'));
        $health = [];
        $recorder = new DetectionRecorder($delegate, 1, static function (string $code) use (&$health): void {
            $health[] = $code;
        });
        $artifact = new DisenchantOccurrence('disenchant.it.magic_value.detected.v1', ['count' => 1]);

        $recorder->record($artifact);
        $recorder->record($artifact);

        self::assertSame(['recording_delivery_failed', 'recording_truncated'], $health);
    }

    public function testMissingHealthCallbackLogsDeliveryFailure(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'detection-health-');
        self::assertIsString($log);
        $previousLog = ini_set('error_log', $log);
        try {
            $delegate = $this->createMock(ExecutionRecorderInterface::class);
            $delegate->method('record')->willThrowException(new RuntimeException('secret'));
            $recorder = new DetectionRecorder($delegate, 1);
            $recorder->record(new DisenchantOccurrence('disenchant.it.magic_value.detected.v1', ['count' => 1]));

            $output = file_get_contents($log);
            self::assertIsString($output);
            self::assertStringContainsString('recording_delivery_failed', $output);
            self::assertStringNotContainsString('secret', $output);
        } finally {
            ini_set('error_log', (string) $previousLog);
            unlink($log);
        }
    }

    public function testNestedHealthReportFallsBackWithoutReenteringCallback(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'detection-health-');
        self::assertIsString($log);
        $previousLog = ini_set('error_log', $log);
        try {
            $delegate = $this->createMock(ExecutionRecorderInterface::class);
            $delegate->method('record')->willThrowException(new RuntimeException('secret'));
            $artifact = new DisenchantOccurrence('disenchant.it.magic_value.detected.v1', ['count' => 1]);
            $health = [];
            $recorder = null;
            $recorder = new DetectionRecorder($delegate, 1, static function (string $code) use (
                &$health,
                &$recorder,
                $artifact,
            ): void {
                $health[] = $code;
                if ($recorder instanceof DetectionRecorder) {
                    $recorder->record($artifact);
                }
            });
            $recorder->record($artifact);

            self::assertSame(['recording_delivery_failed'], $health);
            $output = file_get_contents($log);
            self::assertIsString($output);
            self::assertStringContainsString('recording_truncated', $output);
            self::assertStringNotContainsString('secret', $output);
        } finally {
            ini_set('error_log', (string) $previousLog);
            unlink($log);
        }
    }
}
