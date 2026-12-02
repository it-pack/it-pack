<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;

final class DetectionConfigurationValidator implements DetectionConfigurationValidatorInterface
{
    /** @param array<string, mixed> $values
     *  @return array{?string, bool, int}
     */
    public function validate(array $values): array
    {
        [$output, $promotion, $verification, $semconv] = $this->sections($values);
        $minimum = $values['minOccurrences'] ?? null;
        $format = $this->format($output);
        $this->validateOutputAndPromotion($output, $promotion);
        $this->validateOptions($verification, $semconv, $minimum);

        return [$format, $promotion['fqcn'], $minimum];
    }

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
            throw new InvalidArgumentException('Unsupported detection configuration.');
        }
        $this->validateOutputValues($output, $promotion);
    }

    /** @param array<mixed> $output
     *  @param array<mixed> $promotion
     */
    private function validateOutputValues(array $output, array $promotion): void
    {
        if (!is_bool($promotion['fqcn'] ?? null) || ($output['includeSourceDetails'] ?? null) !== false) {
            throw new InvalidArgumentException('Unsupported detection configuration.');
        }
    }

    /** @phpstan-assert positive-int $minimum */
    private function validateOptions(mixed $verification, mixed $semconv, mixed $minimum): void
    {
        if (!is_int($minimum) || $minimum < 1) {
            throw new InvalidArgumentException('Unsupported detection configuration.');
        }
        if (!is_array($verification) || !is_array($semconv)) {
            throw new InvalidArgumentException('Unsupported detection configuration.');
        }
        $this->validateDisabledOptions($verification, $semconv);
    }

    /** @param array<mixed> $verification
     *  @param array<mixed> $semconv
     */
    private function validateDisabledOptions(array $verification, array $semconv): void
    {
        if (($verification['syntax'] ?? null) !== false || ($semconv['enabled'] ?? null) !== false) {
            throw new InvalidArgumentException('Unsupported detection configuration.');
        }
    }
}
