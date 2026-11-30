<?php

declare(strict_types=1);

namespace Tests\Unit;

use ItPack\DisenchantIt\Contract\Reporting\ExecutionRecorderInterface;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScope;
use ItPack\DisenchantItCommand\Factory\DisenchanterFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DisenchanterFactory::class)]
final class DisenchanterFactoryTest extends TestCase
{
    public function testDefaultRecorderAllowsDetection(): void
    {
        $disenchanter = new DisenchanterFactory()->build();

        self::assertArrayHasKey(
            'example',
            $disenchanter->detect('<?php class Example { public function value(): string { return "example"; } }'),
        );
    }

    public function testInjectedRecorderReceivesArtifacts(): void
    {
        $recorder = $this->createMock(ExecutionRecorderInterface::class);
        $recorder->expects($this->atLeastOnce())->method('record');

        new DisenchanterFactory($recorder)
            ->build()
            ->detect('<?php class Example { public function value(): string { return "example"; } }');
    }

    public function testScopedFactoryUsesInjectedRecorder(): void
    {
        $recorder = $this->createMock(ExecutionRecorderInterface::class);
        $recorder->expects($this->atLeastOnce())->method('record');

        new DisenchanterFactory($recorder)
            ->buildWithScope(new DisenchantScope())
            ->detect('<?php class Example { public function value(): string { return "example"; } }');
    }
}
