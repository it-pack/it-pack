<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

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
    private const int MAX_BYTES = 262144;

    private const string SCHEMA_FILE = __DIR__ . '/../../schema/configuration.schema.json';

    public function __construct(
        private Validator $validator = new Validator(),
    ) {
    }

    public function decode(string $json): stdClass
    {
        if (strlen($json) > self::MAX_BYTES || !json_validate($json)) {
            $this->throw('Invalid configuration.');
        }

        try {
            $decoded = json_decode($json, false, 33, JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            $this->throw('Invalid configuration.', $jsonException);
        }

        $schemaJson = @file_get_contents(self::SCHEMA_FILE);
        if ($schemaJson === false) {
            throw new RuntimeException('Configuration schema is unavailable.');
        }
        try {
            $schema = json_decode(
                $schemaJson,
                false,
                512,
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $jsonException) {
            throw new RuntimeException('Configuration schema is invalid.', previous: $jsonException);
        }
        if (!$schema instanceof stdClass) {
            throw new RuntimeException('Configuration schema is invalid.');
        }

        if (!$decoded instanceof stdClass) {
            $this->throw('Invalid configuration.');
        }
        if ($this->validator->validate($decoded, $schema) !== Validator::ERROR_NONE) {
            $this->throw('Invalid configuration.');
        }
        if (!$decoded instanceof stdClass) {
            $this->throw('Invalid configuration.');
        }

        return $decoded;
    }

    private function throw(string $message, ?Throwable $previous = null): never
    {
        throw new ValueError($message, previous: $previous);
    }
}
