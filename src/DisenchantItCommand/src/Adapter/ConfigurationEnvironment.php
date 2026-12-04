<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use Closure;
use ItPack\ConfigureIt\Adapter\EnvLoader;
use ItPack\ConfigureIt\Contract\ConfigurationDocumentInterface;
use ItPack\ConfigureIt\Contract\ConfigurationLoaderInterface;
use ItPack\ConfigureIt\Contract\ConfigurationReaderInterface;
use ItPack\ConfigureIt\Contract\ValueObject\ConfigurationResourceInterface;
use ItPack\ConfigureIt\Core\ConfigurationDocument;
use ItPack\ConfigureIt\Exception\ReadException;
use ItPack\ConfigureIt\ValueObject\Format;

/** Supplies a captured environment or explicit programmatic values to the ENV layer. */
final readonly class ConfigurationEnvironment implements ConfigurationReaderInterface, ConfigurationLoaderInterface
{
    /**
     * @param array<string, string>|string|ReadException $snapshot
     * @param Closure(array<string, mixed>): array<string, mixed> $map
     */
    public function __construct(
        private array|string|ReadException $snapshot,
        private Closure $map,
    ) {
    }

    /** @noinspection PhpParameterNameChangedDuringInheritanceInspection */
    public function supports(ConfigurationResourceInterface|Format $resource): bool
    {
        return $resource instanceof Format
            ? $resource === Format::ENV
            : $resource->format() === Format::ENV && str_starts_with($resource->uri(), 'env://');
    }

    public function read(ConfigurationResourceInterface $resource): string
    {
        if (!$this->supports($resource)) {
            throw new ReadException('Unable to read environment configuration.');
        }
        if ($this->snapshot instanceof ReadException) {
            throw $this->snapshot;
        }

        return is_string($this->snapshot) ? $this->snapshot : '';
    }

    public function name(): string
    {
        return 'command-environment';
    }

    public function load(string $raw): ConfigurationDocumentInterface
    {
        $values = is_array($this->snapshot) ? $this->snapshot : new EnvLoader()->load($raw)->toArray();

        return new ConfigurationDocument(($this->map)($values), Format::ENV, 'environment');
    }
}
