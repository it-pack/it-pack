<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;

final class DetectionConfigurationValidator implements DetectionConfigurationValidatorInterface
{
    use ConfigurationValidationRules;

    /** @param array<string, mixed> $values
     *  @return array{format: string, fqcn: bool, minimum: int, extra: int, scope: array<string, mixed>}
     */
    public function validate(array $values): array
    {
        [$output, $promotion, $verification, $semconv] = $this->sections($values);
        $minimum = $values['minOccurrences'] ?? null;
        $this->validateOutputAndPromotion($output, $promotion);
        $this->validateMinimumAndArrays($verification, $semconv, $minimum);
        $this->assertSemconvDisabled($semconv);
        $this->assertSyntaxDisabled($verification);
        $maxFindings = $this->maxFindings($values);

        /** @var string $format */
        $format = $this->format($output);
        /** @var array<string, mixed> $scope */
        $scope = $values['scope'] ?? [];

        return [
            'format' => $format,
            'fqcn' => $promotion['fqcn'],
            'minimum' => $minimum,
            'extra' => $maxFindings,
            'scope' => $scope,
        ];
    }

    /** @return non-empty-string */
    protected function unsupportedConfigurationMessage(): string
    {
        return 'Unsupported detection configuration.';
    }

    /** @param array<mixed> $verification */
    private function assertSyntaxDisabled(array $verification): void
    {
        if (($verification['syntax'] ?? null) !== false) {
            throw new InvalidArgumentException($this->unsupportedConfigurationMessage());
        }
    }

    /** @param array<string, mixed> $values */
    private function maxFindings(array $values): int
    {
        /** @var array{format: string, includeSourceDetails?: bool, maxFindings?: int} $output */
        $output = $values['output'] ?? ['format' => 'text'];
        $maxFindings = $output['maxFindings'] ?? ResultInterface::MAX_FINDINGS;
        if ($maxFindings < 1 || $maxFindings > 10000) {
            throw new InvalidArgumentException('Invalid configuration.');
        }

        return $maxFindings;
    }
}
