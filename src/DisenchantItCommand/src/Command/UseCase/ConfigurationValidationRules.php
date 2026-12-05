<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;

/**
 * Shared configuration-validation rules for the source-scanning commands.
 *
 * Both detection (read-only) and the source-mutating commands (check, fix) accept
 * the same output, promotion, minimum-occurrence and SemConv constraints; only the
 * handling of `verification.syntax` differs. Keeping the common rules here gives
 * them a single source of truth so the commands cannot drift apart.
 */
trait ConfigurationValidationRules
{
    /** @return non-empty-string */
    abstract protected function unsupportedConfigurationMessage(): string;

    /** @param array<string, mixed> $values
     *  @return array{mixed, mixed, mixed, mixed}
     */
    private function sections(array $values): array
    {
        return [
            $values['output'] ?? null,
            $values['promotion'] ?? null,
            $values['verification'] ?? null,
            $values['semconv'] ?? null,
        ];
    }

    private function format(mixed $output): ?string
    {
        $format = is_array($output) ? ($output['format'] ?? null) : null;
        if ($format !== null && !OutputFormat::isValid($format)) {
            throw new InvalidArgumentException('Invalid output format.');
        }

        return $format;
    }

    /** @phpstan-assert array{includeSourceDetails: false} $output
     *  @phpstan-assert array{fqcn: bool} $promotion
     */
    private function validateOutputAndPromotion(mixed $output, mixed $promotion): void
    {
        if (!is_array($output) || !is_array($promotion)) {
            throw new InvalidArgumentException($this->unsupportedConfigurationMessage());
        }
        $this->validateOutputValues($output, $promotion);
    }

    /** @param array<mixed> $output
     *  @param array<mixed> $promotion
     */
    private function validateOutputValues(array $output, array $promotion): void
    {
        if (!is_bool($promotion['fqcn'] ?? null) || ($output['includeSourceDetails'] ?? null) !== false) {
            throw new InvalidArgumentException($this->unsupportedConfigurationMessage());
        }
        $this->validatePromotionSwitch($promotion, 'flagSets');
        $this->validatePromotionSwitch($promotion, 'backedEnums');
    }

    /** @param array<mixed> $promotion */
    private function validatePromotionSwitch(array $promotion, string $key): void
    {
        if (array_key_exists($key, $promotion) && !is_bool($promotion[$key])) {
            throw new InvalidArgumentException($this->unsupportedConfigurationMessage());
        }
    }

    /** @phpstan-assert positive-int $minimum
     *  @phpstan-assert array<mixed> $verification
     *  @phpstan-assert array<mixed> $semconv
     */
    private function validateMinimumAndArrays(mixed $verification, mixed $semconv, mixed $minimum): void
    {
        if (!is_int($minimum) || $minimum < 1) {
            throw new InvalidArgumentException($this->unsupportedConfigurationMessage());
        }
        if (!is_array($verification) || !is_array($semconv)) {
            throw new InvalidArgumentException($this->unsupportedConfigurationMessage());
        }
    }

    /** @param array<mixed> $semconv */
    private function assertSemconvDisabled(array $semconv): void
    {
        if (($semconv['enabled'] ?? null) !== false) {
            throw new InvalidArgumentException($this->unsupportedConfigurationMessage());
        }
    }
}
