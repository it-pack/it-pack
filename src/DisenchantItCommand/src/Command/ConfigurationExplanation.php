<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

use InvalidArgumentException;
use JsonSerializable;

/** A deliberately lossy report: paths and arbitrary strings are never disclosed. */
final readonly class ConfigurationExplanation implements JsonSerializable
{
    private const array FIELDS = [
        'version', 'paths', 'exclude', 'minOccurrences', 'promotion.fqcn',
        'output.format', 'output.includeSourceDetails', 'verification.syntax',
        'semconv.enabled', 'semconv.path',
    ];

    /** @var array<string, array{value: bool|int|string|null, origin: string}> */
    private array $entries;

    /** @param array<string, mixed> $values
     * @param array<string, string> $origins
     */
    public function __construct(array $values, array $origins)
    {
        $entries = [];
        foreach (self::FIELDS as $field) {
            $parts = explode('.', $field);
            $value = $values[$parts[0]] ?? null;
            if (count($parts) === 2) {
                $value = is_array($value) ? ($value[$parts[1]] ?? null) : null;
            }
            $origin = $origins[$field] ?? 'default';
            if (!in_array($origin, ['default', 'file', 'environment', 'cli'], true)) {
                throw new InvalidArgumentException('Invalid configuration origin.');
            }
            $visible = is_bool($value) || is_int($value) || $value === null
                || ($field === 'output.format' && in_array($value, ['text', 'json'], true));
            $entries[$field] = [
                'value' => $visible ? $value : '[redacted]',
                'origin' => $origin,
            ];
        }
        $this->entries = $entries;
    }

    /** @return array<string, array{value: bool|int|string|null, origin: string}> */
    public function jsonSerialize(): array
    {
        return $this->entries;
    }
}
