<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

interface SourceConfigurationValidatorInterface
{
    /**
     * Validate the resolved configuration values for the source-mutating commands
     * (check, fix).
     *
     * @param array<string, mixed> $values
     * @return array{?string, bool, int, bool} format, fqcn, minimum, verifySyntax
     */
    public function validate(array $values): array;
}
