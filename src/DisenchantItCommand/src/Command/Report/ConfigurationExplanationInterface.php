<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

use JsonSerializable;

interface ConfigurationExplanationInterface extends JsonSerializable
{
    /**
     * @return array<string, array{value: bool|int|string|null, origin: string}>
     */
    public function jsonSerialize(): array;
}
