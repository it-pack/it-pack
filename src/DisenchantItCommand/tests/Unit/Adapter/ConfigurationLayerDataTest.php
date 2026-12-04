<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use ItPack\ConfigureIt\Contract\ValueObject\ConfigurationResourceInterface;
use ItPack\ConfigureIt\ValueObject\ConfigurationResource;
use ItPack\ConfigureIt\ValueObject\Format;
use ItPack\DisenchantItCommand\Adapter\ConfigurationLayerData;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ConfigurationLayerData::class)]
final class ConfigurationLayerDataTest extends TestCase
{
    public function testDiscoversAllLayerNames(): void
    {
        $subject = new ConfigurationLayerData(['default' => [], 'file' => [], 'environment' => [], 'cli' => []]);

        $resources = iterator_to_array($subject->discover());

        self::assertCount(4, $resources);
        $uris = array_map(static fn (ConfigurationResourceInterface $r): string => $r->uri(), $resources);
        self::assertSame(['default', 'file', 'environment', 'cli'], $uris);
        foreach ($resources as $resource) {
            self::assertSame(Format::UNKNOWN, $resource->format());
        }
    }

    public function testSupportsKnownLayerAndUnknownFormat(): void
    {
        $subject = new ConfigurationLayerData(['default' => [], 'file' => [], 'environment' => [], 'cli' => []]);

        self::assertTrue($subject->supports(Format::fromString('unknown')));
        self::assertTrue($subject->supports(new ConfigurationResource('default', Format::UNKNOWN)));
        self::assertTrue($subject->supports(new ConfigurationResource('cli', Format::UNKNOWN)));
        self::assertFalse($subject->supports(new ConfigurationResource('missing', Format::UNKNOWN)));
    }

    public function testReadReturnsLayerName(): void
    {
        $subject = new ConfigurationLayerData(['default' => [], 'file' => [], 'environment' => [], 'cli' => []]);

        $result = $subject->read(new ConfigurationResource('default', Format::UNKNOWN));

        self::assertSame('default', $result);
    }

    public function testReadRejectsUnknownLayer(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to read configuration.');
        $subject = new ConfigurationLayerData(['default' => []]);

        $subject->read(new ConfigurationResource('missing', Format::UNKNOWN));
    }

    public function testLoadReturnsLayerDataAndOrigin(): void
    {
        $subject = new ConfigurationLayerData([
            'default' => ['key' => 'value'],
            'file' => fn (): array => ['closure' => true],
        ]);

        $document = $subject->load('default');
        self::assertSame(['key' => 'value'], $document->toArray());
        self::assertSame('default', $document->origin());

        $document = $subject->load('file');
        self::assertSame(['closure' => true], $document->toArray());
        self::assertSame('file', $document->origin());
    }

    public function testLoadRejectsUnknownLayer(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to read configuration.');
        $subject = new ConfigurationLayerData(['default' => []]);

        $subject->load('missing');
    }

    public function testNameReturnsCommandLayer(): void
    {
        $subject = new ConfigurationLayerData([]);

        self::assertSame('command-layer', $subject->name());
    }
}
