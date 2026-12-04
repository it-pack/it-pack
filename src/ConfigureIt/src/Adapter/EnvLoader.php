<?php

declare(strict_types=1);

namespace ItPack\ConfigureIt\Adapter;

use ItPack\ConfigureIt\Contract\ConfigurationDocumentFactoryInterface;
use ItPack\ConfigureIt\Contract\ConfigurationDocumentInterface;
use ItPack\ConfigureIt\Contract\ConfigurationLoaderInterface;
use ItPack\ConfigureIt\Core\ConfigurationDocumentFactory;
use ItPack\ConfigureIt\Exception\ParseException;
use ItPack\ConfigureIt\ValueObject\Format;

/**
 * Parses EnvReader's lossless transport or a legacy "KEY=VALUE" body.
 *
 * Deliberately dumb, symmetric with {@see JsonLoader} and {@see PhpLoader}:
 * decodes syntax only. Keys are kept flat (no dot/underscore nesting) and
 * values stay strings — no type coercion. Name-mapping (flat env key to
 * nested config path) and type casting (string to bool/int/list/...) are
 * later pipeline concerns, not this loader's job.
 *
 * Implements the `ConfigurationLoader` port.
 *
 * @see docs/architecture/MODEL.md "Configuration Loader"
 */
final readonly class EnvLoader implements ConfigurationLoaderInterface
{
    public const string TRANSPORT_PREFIX = "\0configure-it-env-v1\n";

    public function __construct(
        private ConfigurationDocumentFactoryInterface $documentFactory = new ConfigurationDocumentFactory(),
    ) {
    }

    public function name(): string
    {
        return 'env-loader';
    }
    public function supports(Format $format): bool
    {
        return Format::ENV === $format;
    }

    public function load(string $raw): ConfigurationDocumentInterface
    {
        $data = [];

        if (str_starts_with($raw, self::TRANSPORT_PREFIX)) {
            $body = substr($raw, strlen(self::TRANSPORT_PREFIX));
            foreach ('' === $body ? [] : explode("\n", $body) as $line) {
                $parts = explode(':', $line);
                if (2 !== count($parts)) {
                    throw new ParseException('Invalid ENV transport.');
                }
                $key = base64_decode($parts[0], true);
                $value = base64_decode($parts[1], true);
                if (false === $key || '' === $key || false === $value) {
                    throw new ParseException('Invalid ENV transport.');
                }
                $data[$key] = $value;
            }

            return $this->documentFactory->build($data, Format::ENV);
        }

        $lines = preg_split('/\R/', $raw);
        $lines = false === $lines ? [] : $lines;

        foreach ($lines as $line) {
            $line = trim($line);

            if ('' === $line || str_starts_with($line, '#')) {
                continue;
            }

            $separatorPosition = strpos($line, '=');

            if (false === $separatorPosition) {
                throw new ParseException('Invalid ENV line, expected "KEY=VALUE".');
            }

            $key = trim(substr($line, 0, $separatorPosition));

            if ('' === $key) {
                throw new ParseException('Invalid ENV line, empty key.');
            }

            $data[$key] = substr($line, $separatorPosition + 1);
        }

        return $this->documentFactory->build($data, Format::ENV);
    }
}
