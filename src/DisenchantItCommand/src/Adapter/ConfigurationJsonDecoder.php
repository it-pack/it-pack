<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Contract\ConfigurationJsonDecoderInterface;
use JsonException;
use stdClass;

/** Validates JSON before ConfigureIt can lose object identity or duplicate keys. */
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
            if (!$decoded instanceof stdClass) {
                throw new InvalidArgumentException('Invalid configuration.');
            }
            $offset = 0;
            $this->checkValue($json, $offset);

            return $decoded;
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Invalid configuration.', previous: $exception);
        }
    }

    private function checkValue(string $json, int &$offset): void
    {
        $this->whitespace($json, $offset);
        $character = $json[$offset];
        if ($character === '{') {
            ++$offset;
            $keys = [];
            $this->whitespace($json, $offset);
            while ($json[$offset] !== '}') {
                $key = $this->string($json, $offset);
                if (isset($keys[$key])) {
                    throw new InvalidArgumentException('Invalid configuration.');
                }
                $keys[$key] = true;
                $this->whitespace($json, $offset);
                ++$offset; // colon, already validated by json_decode
                $this->checkValue($json, $offset);
                $this->whitespace($json, $offset);
                if ($json[$offset] !== ',') {
                    break;
                }
                ++$offset;
                $this->whitespace($json, $offset);
            }
            ++$offset;
        } elseif ($character === '[') {
            ++$offset;
            $this->whitespace($json, $offset);
            while ($json[$offset] !== ']') {
                $this->checkValue($json, $offset);
                $this->whitespace($json, $offset);
                if ($json[$offset] !== ',') {
                    break;
                }
                ++$offset;
            }
            ++$offset;
        } elseif ($character === '"') {
            $this->string($json, $offset);
        } else {
            $offset += strcspn($json, ",]} \t\r\n", $offset);
        }
    }

    private function string(string $json, int &$offset): string
    {
        $start = $offset++;
        while ($json[$offset] !== '"') {
            if ($json[$offset] === '\\') {
                ++$offset;
            }
            ++$offset;
        }
        ++$offset;

        $value = json_decode(substr($json, $start, $offset - $start), true, 32, JSON_THROW_ON_ERROR);
        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid configuration.');
        }

        return $value;
    }

    private function whitespace(string $json, int &$offset): void
    {
        $offset += strspn($json, " \t\r\n", $offset);
    }
}
