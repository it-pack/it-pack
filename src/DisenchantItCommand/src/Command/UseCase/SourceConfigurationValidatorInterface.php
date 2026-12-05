<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

interface SourceConfigurationValidatorInterface extends ConfigurationValidatorInterface
{
    /**
     * Validate the resolved configuration values for the source-mutating commands
     * (check, fix).
     *
     * @param array<string, mixed> $values
     * @return array{format: string, fqcn: bool, minimum: int, extra: bool, scope: array<string, mixed>}
     */
    public function validate(array $values): array;
}
