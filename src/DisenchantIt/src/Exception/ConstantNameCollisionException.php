<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Exception;

use ItPack\DisenchantIt\Contract\DisenchantItExceptionInterface;
use RuntimeException;

final class ConstantNameCollisionException extends RuntimeException implements DisenchantItExceptionInterface
{
    public function __construct(string $className, string $constantName)
    {
        parent::__construct(sprintf('Conflicting declarations for constant %s::%s.', $className, $constantName));
    }
}
