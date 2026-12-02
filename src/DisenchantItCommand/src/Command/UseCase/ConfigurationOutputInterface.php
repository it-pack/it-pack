<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

interface ConfigurationOutputInterface
{
    /**
     * @param array{values: array<string, mixed>, origins: array<string, string>} $resolved
     * @return array{array{values: array<string, mixed>, origins: array<string, string>}, string}
     */
    public function apply(array $resolved, ?string $override): array;
}
