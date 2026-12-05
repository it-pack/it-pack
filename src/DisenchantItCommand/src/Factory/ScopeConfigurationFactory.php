<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Factory;

use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScope;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScopeInterface;
use ItPack\DisenchantItCommand\Contract\ScopeConfigurationFactoryInterface;

/**
 * Factory for creating DisenchantScope from validated configuration.
 *
 * Assumes the input configuration has already been validated by the schema.
 * Pure conversion without validation - the schema handles all validation.
 */
final class ScopeConfigurationFactory implements ScopeConfigurationFactoryInterface
{
    public function create(array $scopeValues, bool $convertFqcnToClassConst): DisenchantScopeInterface
    {
        $defaults = $this->defaults($scopeValues);

        return new DisenchantScope(
            includePaths: $defaults['includePaths'],
            excludePaths: $defaults['excludePaths'],
            excludeLiteralValues: $defaults['excludeLiteralValues'],
            ignoreTests: $defaults['ignoreTests'],
            maxHeredocBodyChars: $defaults['maxHeredocBodyChars'],
            convertFqcnToClassConst: $convertFqcnToClassConst,
        );
    }

    /**
     * @param array<string, mixed> $scopeValues
     * @return array{
     *     includePaths: list<string>,
     *     excludePaths: list<string>,
     *     excludeLiteralValues: list<string>,
     *     ignoreTests: bool,
     *     maxHeredocBodyChars: int,
     * }
     */
    private function defaults(array $scopeValues): array
    {
        /** @var list<string> $includePaths */
        $includePaths = $this->value($scopeValues, 'includePaths', []);
        /** @var list<string> $excludePaths */
        $excludePaths = $this->value($scopeValues, 'excludePaths', []);
        /** @var list<string> $excludeLiteralValues */
        $excludeLiteralValues = $this->value($scopeValues, 'excludeLiteralValues', []);
        /** @var bool $ignoreTests */
        $ignoreTests = $this->value($scopeValues, 'ignoreTests', false);
        /** @var int $maxHeredocBodyChars */
        $maxHeredocBodyChars = $this->value(
            $scopeValues,
            'maxHeredocBodyChars',
            DisenchantScopeInterface::DEFAULT_MAX_HEREDOC_BODY_CHARS,
        );

        return [
            'includePaths' => $includePaths,
            'excludePaths' => $excludePaths,
            'excludeLiteralValues' => $excludeLiteralValues,
            'ignoreTests' => $ignoreTests,
            'maxHeredocBodyChars' => $maxHeredocBodyChars,
        ];
    }

    /** @param array<string, mixed> $scopeValues */
    private function value(array $scopeValues, string $key, mixed $default): mixed
    {
        return $scopeValues[$key] ?? $default;
    }
}
