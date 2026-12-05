<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

interface ConfigurationValidatorInterface
{
    /**
     * @param array<string, mixed> $values
     * @return array{format: string, fqcn: bool, minimum: int, extra: mixed, scope: array<string, mixed>}
     */
    public function validate(array $values): array;
}
