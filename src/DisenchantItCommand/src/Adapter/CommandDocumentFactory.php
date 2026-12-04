<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use ItPack\ConfigureIt\Contract\ConfigurationDocumentFactoryInterface;
use ItPack\ConfigureIt\Contract\ConfigurationDocumentInterface;
use ItPack\ConfigureIt\Core\ConfigurationDocumentFactory;
use ItPack\ConfigureIt\ValueObject\Format;

final readonly class CommandDocumentFactory implements ConfigurationDocumentFactoryInterface
{
    public function build(
        array $data,
        Format $format,
        ?string $origin = null,
        ?string $adapter = null,
        ?string $layerId = null,
    ): ConfigurationDocumentInterface {
        return new ConfigurationDocumentFactory()->build(
            $data,
            $format,
            $format === Format::ENV && $origin === 'env://environment' ? 'environment' : $origin,
            $adapter,
            $layerId,
        );
    }
}
