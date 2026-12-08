<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use Closure;
use InvalidArgumentException;
use ItPack\ConfigureIt\Contract\ConfigurationDocumentInterface;
use ItPack\ConfigureIt\Contract\ConfigurationLoaderInterface;
use ItPack\ConfigureIt\Core\ConfigurationDocument;
use ItPack\ConfigureIt\ValueObject\Format;
use ItPack\DisenchantItCommand\Contract\ConfigurationJsonDecoderInterface;

final readonly class ConfigurationFileLoader implements ConfigurationLoaderInterface
{
    /** @param Closure(mixed, string, bool, bool): list<string> $normalize */
    public function __construct(
        private ConfigurationJsonDecoderInterface $decoder,
        private string $base,
        private Closure $normalize,
    ) {
    }

    public function name(): string
    {
        return 'selected-json';
    }

    public function supports(Format $format): bool
    {
        return $format === Format::JSON;
    }

    public function load(string $raw): ConfigurationDocumentInterface
    {
        $data = $this->decoder->decode($raw);
        $this->validateKeys($data);
        $this->removeEmptyObjects($data);
        $this->encodeDictionaryKeys($data);
        $this->normalizePaths($data);

        return new ConfigurationDocument($data, Format::JSON, 'file');
    }

    /** @param array<string, mixed> $data */
    private function encodeDictionaryKeys(array &$data): void
    {
        if (!isset($data['dictionary']) || !is_array($data['dictionary'])) {
            return;
        }
        $encoded = [];
        // ConfigureIt treats dots in graph keys as path separators.
        foreach ($data['dictionary'] as $key => $value) {
            $key = (string) $key;
            if (strlen($key) > 4096) {
                throw new InvalidArgumentException('Invalid configuration.');
            }
            $encoded['d_' . bin2hex($key)] = $value;
        }
        $data['dictionary'] = $encoded;
    }

    /** @param array<string, mixed> $data */
    private function validateKeys(array $data): void
    {
        foreach (array_keys($data) as $key) {
            if (!is_string($key)) {
                throw new InvalidArgumentException('Invalid configuration.');
            }
        }
    }

    /** @param array<string, mixed> $data */
    private function removeEmptyObjects(array &$data): void
    {
        foreach (['scope', 'promotion', 'output', 'verification', 'semconv'] as $key) {
            if (($data[$key] ?? null) === []) {
                unset($data[$key]);
            }
        }
    }

    /** @param array<string, mixed> $data */
    private function normalizePaths(array &$data): void
    {
        if (isset($data['paths'])) {
            $data['paths'] = ($this->normalize)($data['paths'], $this->base, true, false);
        }
        if (isset($data['exclude'])) {
            $data['exclude'] = ($this->normalize)($data['exclude'], $this->base, false, true);
        }
        $this->normalizeSemconvPath($data);
    }

    /** @param array<string, mixed> $data */
    private function normalizeSemconvPath(array &$data): void
    {
        if (isset($data['semconv']) && is_array($data['semconv']) && isset($data['semconv']['path'])) {
            $data['semconv']['path'] = ($this->normalize)([$data['semconv']['path']], $this->base, true, false)[0];
        }
    }
}
