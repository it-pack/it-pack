<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use Closure;
use ItPack\ConfigureIt\Contract\ConfigurationDocumentInterface;
use ItPack\ConfigureIt\Contract\ConfigurationLoaderInterface;
use ItPack\ConfigureIt\Contract\ConfigurationReaderInterface;
use ItPack\ConfigureIt\Contract\ConfigurationSourceInterface;
use ItPack\ConfigureIt\Contract\ValueObject\ConfigurationResourceInterface;
use ItPack\ConfigureIt\Core\ConfigurationDocument;
use ItPack\ConfigureIt\ValueObject\ConfigurationResource;
use ItPack\ConfigureIt\ValueObject\Format;
use RuntimeException;

/** Supplies already validated layer data without reading arbitrary resources. */
final readonly class ConfigurationLayerData implements
    ConfigurationSourceInterface,
    ConfigurationReaderInterface,
    ConfigurationLoaderInterface
{
    /** @param array<string, array<string, mixed>|Closure(): array<string, mixed>> $layers */
    public function __construct(private array $layers)
    {
    }

    public function discover(): iterable
    {
        foreach (array_keys($this->layers) as $name) {
            yield new ConfigurationResource($name, Format::UNKNOWN);
        }
    }

    /** @noinspection PhpParameterNameChangedDuringInheritanceInspection */
    public function supports(ConfigurationResourceInterface|Format $resource): bool
    {
        return $resource instanceof Format ? $resource === Format::UNKNOWN : isset($this->layers[$resource->uri()]);
    }

    public function read(ConfigurationResourceInterface $resource): string
    {
        if (!isset($this->layers[$resource->uri()])) {
            throw new RuntimeException('Unable to read configuration.');
        }

        return $resource->uri();
    }

    public function name(): string
    {
        return 'command-layer';
    }

    public function load(string $raw): ConfigurationDocumentInterface
    {
        if (!isset($this->layers[$raw])) {
            throw new RuntimeException('Unable to read configuration.');
        }

        $data = $this->layers[$raw];

        return new ConfigurationDocument($data instanceof Closure ? $data() : $data, Format::UNKNOWN, $raw);
    }
}
