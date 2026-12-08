<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

use JsonSerializable;

interface ConfigurationExplanationInterface extends JsonSerializable
{
    /**
     * @return array<string, array{value: mixed, origin: 'default'|'file'|'environment'|'cli'}>
     */
    public function jsonSerialize(): array;
}
