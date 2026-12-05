<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

interface DetectionConfigurationValidatorInterface extends ConfigurationValidatorInterface
{
    /** @param array<string, mixed> $values
     *  @return array{format: string, fqcn: bool, minimum: int, extra: int, scope: array<string, mixed>}
     */
    public function validate(array $values): array;
}
