<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Exception;

use ItPack\DisenchantIt\Contract\DisenchantItExceptionInterface;
use RuntimeException;

final class MixedConstantGroupException extends RuntimeException implements DisenchantItExceptionInterface
{
    public function __construct()
    {
        parent::__construct('A class constant cannot replace a group containing distinct scalar values or types.');
    }
}
