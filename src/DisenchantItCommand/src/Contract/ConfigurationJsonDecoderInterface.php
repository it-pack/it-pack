<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

interface ConfigurationJsonDecoderInterface
{
    /** @return array<string, mixed> */
    public function decode(string $json): array;
}
