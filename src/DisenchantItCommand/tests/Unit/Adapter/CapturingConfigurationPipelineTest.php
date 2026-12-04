<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use ItPack\ConfigureIt\Contract\ConfigurationDocumentFactoryInterface;
use ItPack\ConfigureIt\Contract\ConfigurationGraphInterface;
use ItPack\ConfigureIt\Contract\ConfigurationPipelineInterface;
use ItPack\ConfigureIt\Core\ConfigurationDocument;
use ItPack\ConfigureIt\Core\ConfigurationGraph;
use ItPack\ConfigureIt\Core\ConfigurationNode;
use ItPack\ConfigureIt\ValueObject\Format;
use ItPack\DisenchantItCommand\Adapter\CapturingConfigurationPipeline;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(CapturingConfigurationPipeline::class)]
final class CapturingConfigurationPipelineTest extends TestCase
{
    private function pipeline(bool $throw = false): CapturingConfigurationPipeline
    {
        $inner = $this->createMock(ConfigurationPipelineInterface::class);
        $inner->expects($this->once())->method('run')
            ->willReturnCallback(static function () use ($throw): ConfigurationGraphInterface {
                if ($throw) {
                    throw new RuntimeException('pipeline failed');
                }

                return new ConfigurationGraph([new ConfigurationNode('key', 'value', 'source', 0, [])]);
            });
        $factory = $this->createMock(ConfigurationDocumentFactoryInterface::class);
        $captured = null;
        $capture = function (ConfigurationGraphInterface $graph) use (&$captured): void {
            $captured = $graph;
        };

        return new CapturingConfigurationPipeline($inner, $factory, $capture);
    }

    public function testRunsInnerPipelineAndCapturesGraph(): void
    {
        $subject = $this->pipeline();

        $graph = $subject->run([new ConfigurationDocument([], Format::JSON, 'default')]);

        self::assertSame('value', $graph->nodes()['key']->value());
    }

    public function testPropagatesInnerPipelineExceptions(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pipeline failed');
        $subject = $this->pipeline(true);

        $subject->run([]);
    }

    public function testCaptureReceivesGraphAfterRun(): void
    {
        $captured = null;
        $capture = function (ConfigurationGraphInterface $graph) use (&$captured): void {
            $captured = $graph;
        };
        $inner = $this->createMock(ConfigurationPipelineInterface::class);
        $inner->expects($this->once())->method('run')
            ->willReturn(new ConfigurationGraph([new ConfigurationNode('a', 1, 's', 0, [])]));
        $factory = $this->createMock(ConfigurationDocumentFactoryInterface::class);
        $subject = new CapturingConfigurationPipeline($inner, $factory, $capture);

        $returned = $subject->run([]);

        self::assertSame($returned, $captured);
        self::assertSame('a', $returned->nodes()['a']->key());
    }
}
