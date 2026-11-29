<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Contract\ConfigurationJsonDecoderInterface;
use JsonException;
use JsonSchema\Validator;
use RuntimeException;
use stdClass;

/** Validates JSON before ConfigureIt can lose object identity. */
final readonly class ConfigurationJsonDecoder implements ConfigurationJsonDecoderInterface
{
    private const int MAX_BYTES = 262144;

    public function decode(string $json): stdClass
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Invalid configuration.');
        }

        try {
            $decoded = json_decode($json, false, 33, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Invalid configuration.', previous: $exception);
        }

        $schemaJson = @file_get_contents(__DIR__ . '/../../schema/configuration.schema.json');
        if ($schemaJson === false) {
            throw new RuntimeException('Configuration schema is unavailable.');
        }
        try {
            $schema = json_decode($schemaJson, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Configuration schema is invalid.', previous: $exception);
        }
        if (!$schema instanceof stdClass) {
            throw new RuntimeException('Configuration schema is invalid.');
        }

        $validator = new Validator();
        if ($validator->validate($decoded, $schema) !== Validator::ERROR_NONE || !$decoded instanceof stdClass) {
            throw new InvalidArgumentException('Invalid configuration.');
        }

        return $decoded;
    }
}
