<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use InvalidArgumentException;

/**
 * Validates the resolved configuration for check and fix.
 *
 * Unlike detection, the source-mutating commands accept `verification.syntax` as a
 * boolean and report it, but still reject unsupported settings (source details and
 * SemConv) rather than silently ignoring them. The shared output/promotion/minimum/
 * SemConv rules come from ConfigurationValidationRules so they cannot drift from
 * detection.
 */
final class SourceConfigurationValidator implements SourceConfigurationValidatorInterface
{
    use ConfigurationValidationRules;

    /** @param array<string, mixed> $values
     *  @return array{format: string, fqcn: bool, minimum: int, extra: bool, scope: array<string, mixed>}
     */
    public function validate(array $values): array
    {
        [$output, $promotion, $verification, $semconv] = $this->sections($values);
        $minimum = $values['minOccurrences'] ?? null;
        $format = $this->format($output);
        $this->validateOutputAndPromotion($output, $promotion);
        $this->validateMinimumAndArrays($verification, $semconv, $minimum);
        $this->validateSemconv($semconv);
        $verifySyntax = $this->readVerification($verification);
        if ($verifySyntax === null) {
            throw new InvalidArgumentException($this->unsupportedConfigurationMessage());
        }

        /** @var string $format */
        $format = $this->format($output);
        /** @var array<string, mixed> $scope */
        $scope = $values['scope'] ?? [];

        return [
            'format' => $format,
            'fqcn' => $promotion['fqcn'],
            'minimum' => $minimum,
            'extra' => $verifySyntax,
            'scope' => $scope,
        ];
    }

    /** @param array<mixed> $semconv */
    private function validateSemconv(array $semconv): void
    {
        if (!is_bool($semconv['enabled'] ?? null)) {
            throw new InvalidArgumentException($this->unsupportedConfigurationMessage());
        }
        if ($semconv['enabled']) {
            $this->validateSemconvPath($semconv);
        }
    }

    /** @param array<mixed> $semconv */
    private function validateSemconvPath(array $semconv): void
    {
        if (!is_string($semconv['path'] ?? null)) {
            throw new InvalidArgumentException($this->unsupportedConfigurationMessage());
        }
    }

    /**
     * @param array<mixed> $verification
     * @return bool|null null when `syntax` is not a boolean
     */
    private function readVerification(array $verification): ?bool
    {
        $syntax = $verification['syntax'] ?? false;

        return is_bool($syntax) ? $syntax : null;
    }

    /** @return non-empty-string */
    protected function unsupportedConfigurationMessage(): string
    {
        return 'Unsupported source configuration.';
    }
}
