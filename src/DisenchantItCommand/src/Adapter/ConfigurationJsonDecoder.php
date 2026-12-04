<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use ItPack\ConfigureIt\Adapter\JsonLoader;
use ItPack\DisenchantItCommand\Contract\ConfigurationJsonDecoderInterface;
use JsonException;
use JsonSchema\Validator;
use RuntimeException;
use stdClass;
use Throwable;
use ValueError;

/** Validates JSON before ConfigureIt can lose object identity. */
final readonly class ConfigurationJsonDecoder implements ConfigurationJsonDecoderInterface
{
    private const string SCHEMA_FILE = __DIR__ . '/../../schema/configuration.schema.json';

    public function __construct(
        private Validator $validator,
    ) {
    }

    public function decode(string $json): array
    {
        if (strlen($json) > ConfigurationSize::MAX_BYTES || !json_validate($json)) {
            $this->throw('Invalid configuration.');
        }

        $decoded = $this->decodeJson($json);
        $schema = $this->loadSchema();
        if (!$decoded instanceof stdClass) {
            $this->throw('Invalid configuration.');
        }
        $this->validate($decoded, $schema);

        return new JsonLoader()->load($json)->toArray();
    }

    private function decodeJson(string $json): mixed
    {
        try {
            return json_decode($json, false, 33, JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            $this->throw('Invalid configuration.', $jsonException);
        }
    }

    private function loadSchema(): stdClass
    {
        $schemaJson = @file_get_contents(self::SCHEMA_FILE);
        if ($schemaJson === false) {
            throw new RuntimeException('Configuration schema is unavailable.');
        }
        try {
            $schema = json_decode($schemaJson, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new RuntimeException('Configuration schema is invalid.', previous: $jsonException);
        }
        if (!$schema instanceof stdClass) {
            throw new RuntimeException('Configuration schema is invalid.');
        }

        return $schema;
    }

    private function validate(stdClass $decoded, stdClass $schema): void
    {
        if ($this->validator->validate($decoded, $schema) !== Validator::ERROR_NONE) {
            $this->throw('Invalid configuration.');
        }
    }

    private function throw(string $message, ?Throwable $previous = null): never
    {
        throw new ValueError($message, previous: $previous);
    }
}
