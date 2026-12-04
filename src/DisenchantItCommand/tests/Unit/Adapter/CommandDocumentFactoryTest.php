<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use ItPack\ConfigureIt\Contract\ConfigurationDocumentInterface;
use ItPack\ConfigureIt\ValueObject\Format;
use ItPack\DisenchantItCommand\Adapter\CommandDocumentFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CommandDocumentFactory::class)]
final class CommandDocumentFactoryTest extends TestCase
{
    public function testBuildDelegatesToInternalFactory(): void
    {
        $factory = new CommandDocumentFactory();

        $document = $factory->build(['key' => 'value'], Format::fromString('json'), 'origin');

        self::assertInstanceOf(ConfigurationDocumentInterface::class, $document);
        self::assertSame(['key' => 'value'], $document->toArray());
        self::assertSame('origin', $document->origin());
    }

    public function testBuildPreservesAdapterAndLayerId(): void
    {
        $factory = new CommandDocumentFactory();

        $document = $factory->build(['key' => 'value'], Format::fromString('json'), 'origin', 'adapter', 'layerId');

        self::assertSame(['key' => 'value'], $document->toArray());
        self::assertSame('origin', $document->origin());
        self::assertSame('adapter', $document->adapter());
        self::assertSame('layerId', $document->layerId());
    }
}
