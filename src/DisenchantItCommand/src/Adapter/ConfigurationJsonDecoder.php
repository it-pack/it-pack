<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use ItPack\DisenchantItCommand\Contract\ConfigurationJsonDecoderInterface;
use JsonException;
use JsonSchema\Validator;
use Throwable;
use RuntimeException;
use stdClass;
use ValueError;

/** Validates JSON before ConfigureIt can lose object identity. */
final readonly class ConfigurationJsonDecoder implements ConfigurationJsonDecoderInterface
{
    private const int MAX_BYTES = 262144;

    private const string SCHEMA_FILE = __DIR__ . '/../../schema/configuration.schema.json';

    public function __construct(
        private Validator $validator = new Validator(),
    ){}

    public function decode(string $json): stdClass
    {
        if (strlen($json) > self::MAX_BYTES || !json_validate($json)) {
            self::throw('Invalid configuration.');
        }

        try {
            $decoded = json_decode($json, false, 33, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            self::throw('Invalid configuration.', $exception);
        }

        try {
            $schema = json_decode(
                file_get_contents(self::SCHEMA_FILE),
                false,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            throw new RuntimeException('Configuration schema is invalid.', previous: $exception);
        }
        if (!$schema instanceof stdClass) {
            throw new RuntimeException('Configuration schema is invalid.');
        }

        if ($this->validator->validate($decoded, $schema) !== Validator::ERROR_NONE) {
            self::throw(
                sprintf(
                    'Invalid configuration: %s',
                    implode(
                        ', ',
                        array_map(
                            fn (array $error): string => $error['message'],
                            $this->validator->getErrors()
                        )
                    )
                )
            );
        }

        return $decoded;
    }

    private static function throw(string $message, Throwable $previous = null): void
    {
        throw new ValueError($message, previous: $previous);
    }
}
