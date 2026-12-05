<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Adapter\Naming;

use InvalidArgumentException;
use ItPack\DisenchantIt\Contract\Naming\DictionaryNameResolverInterface;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralInterface;
use RuntimeException;
use stdClass;

/**
 * Dictionary-backed name resolver. Holds a literal-value → constant-name map and
 * returns the explicit name for a literal when present, or null to let the
 * caller fall back to generated naming.
 *
 * The map can be supplied inline ({@see create}) or loaded from a JSON file of
 * the form `{"literal value": "CONSTANT_NAME", ...}` ({@see fromFile}). Reading
 * a file is the only side effect and is acceptable for an adapter.
 * JSON input must be an object with string values; other entries are rejected.
 */
final readonly class DictionaryNameResolver implements DictionaryNameResolverInterface
{
    /**
     * @param array<array-key, string> $map literal value => explicit constant name
     */
    public function __construct(
        private array $map,
    ) {
        foreach ($map as $value) {
            if (!is_string($value)) {
                throw new InvalidArgumentException('Naming dictionary values must be strings.');
            }
        }
    }

    /**
     * @param array<array-key, string> $map
     */
    public static function create(array $map): self
    {
        return new self($map);
    }

    public static function fromFile(string $path): self
    {
        if (!is_file($path)) {
            throw new RuntimeException("Naming dictionary file not found: {$path}");
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException("Naming dictionary could not be read: {$path}");
        }

        $decoded = json_decode($contents, false, 512, JSON_THROW_ON_ERROR);
        if (!$decoded instanceof stdClass) {
            throw new RuntimeException("Naming dictionary must be a JSON object: {$path}");
        }

        $map = [];
        foreach (get_object_vars($decoded) as $key => $value) {
            if (!is_string($value)) {
                throw new RuntimeException("Naming dictionary values must be strings: {$path}");
            }
            $map[$key] = $value;
        }

        return new self($map);
    }

    public function resolve(LiteralInterface $lit): ?string
    {
        return $this->map[$lit->value] ?? null;
    }
}
