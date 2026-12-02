<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

interface DetectionConfigurationValidatorInterface
{
    /** @param array<string, mixed> $values
     *  @return array{?string, bool, int}
     */
    public function validate(array $values): array;
}
