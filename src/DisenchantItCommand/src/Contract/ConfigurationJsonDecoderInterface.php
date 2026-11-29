<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

use stdClass;

interface ConfigurationJsonDecoderInterface
{
    public function decode(string $json): stdClass;
}
