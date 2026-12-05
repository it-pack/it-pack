<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

use InvalidArgumentException;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScopeInterface;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;

/** A deliberately lossy report: paths and arbitrary strings are never disclosed. */
final readonly class ConfigurationExplanation implements ConfigurationExplanationInterface
{
    private const array FIELDS = [
        'version', 'paths', 'exclude', 'minOccurrences',
        'promotion.fqcn', 'promotion.flagSets', 'promotion.backedEnums',
        'scope.includePaths', 'scope.excludePaths', 'scope.excludeLiteralValues',
        'scope.ignoreTests', 'scope.maxHeredocBodyChars',
        'output.format', 'output.includeSourceDetails', 'output.maxFindings', 'output.maxReportBytes',
        'output.maxDiagnostics', 'output.maxRecorderEvents',
        'verification.syntax',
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
            $value = $this->fieldValue($values, $field);
            $origin = $origins[$field] ?? 'default';
            if (!in_array($origin, ['default', 'file', 'environment', 'cli'], true)) {
                throw new InvalidArgumentException('Invalid configuration origin.');
            }
            $entries[$field] = [
                'value' => $this->visibleValue($field, $value),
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

    /** @param array<string, mixed> $values */
    private function fieldValue(array $values, string $field): mixed
    {
        $parts = explode('.', $field);
        $value = $values[$parts[0]] ?? null;
        if (count($parts) === 2) {
            if ($parts[0] === 'scope') {
                return $this->scopeFieldValue($value, $parts[1]);
            }
            return $this->nestedFieldValue($value, $parts[1]);
        }

        return $value;
    }

    private function scopeFieldValue(mixed $scope, string $field): mixed
    {
        if (is_array($scope) && array_key_exists($field, $scope)) {
            return $scope[$field];
        }

        return $this->scopeDefault($field);
    }

    /** @return bool|int|array<never> */
    private function scopeDefault(string $field): bool|int|array
    {
        return match ($field) {
            'ignoreTests' => false,
            'maxHeredocBodyChars' => DisenchantScopeInterface::DEFAULT_MAX_HEREDOC_BODY_CHARS,
            default => [],
        };
    }

    private function nestedFieldValue(mixed $value, string $field): mixed
    {
        return is_array($value) ? ($value[$field] ?? null) : null;
    }

    private function visibleValue(string $field, mixed $value): bool|int|string|null
    {
        if ($this->isScalarValueVisible($value)) {
            return $value;
        }

        return $field === 'output.format' && OutputFormat::isValid($value) ? $value : '[redacted]';
    }

    /** @phpstan-assert-if-true bool|int|null $value */
    private function isScalarValueVisible(mixed $value): bool
    {
        return is_bool($value) || is_int($value) || $value === null;
    }
}
