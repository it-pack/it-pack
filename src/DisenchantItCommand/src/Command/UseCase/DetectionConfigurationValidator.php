<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use InvalidArgumentException;

final class DetectionConfigurationValidator implements DetectionConfigurationValidatorInterface
{
    use ConfigurationValidationRules;

    /** @param array<string, mixed> $values
     *  @return array{?string, bool, int}
     */
    public function validate(array $values): array
    {
        [$output, $promotion, $verification, $semconv] = $this->sections($values);
        $minimum = $values['minOccurrences'] ?? null;
        $format = $this->format($output);
        $this->validateOutputAndPromotion($output, $promotion);
        $this->validateMinimumAndArrays($verification, $semconv, $minimum);
        $this->assertSemconvDisabled($semconv);
        if (($verification['syntax'] ?? null) !== false) {
            throw new InvalidArgumentException($this->unsupportedConfigurationMessage());
        }

        return [$format, $promotion['fqcn'], $minimum];
    }

    /** @return non-empty-string */
    protected function unsupportedConfigurationMessage(): string
    {
        return 'Unsupported detection configuration.';
    }
}
