<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Exception;

use ItPack\DisenchantIt\Contract\DisenchantItExceptionInterface;
use RuntimeException;

final class TypeNameCollisionException extends RuntimeException implements DisenchantItExceptionInterface
{
    public function __construct(string $name)
    {
        parent::__construct(sprintf('Conflicting declaration for generated type %s.', $name));
    }
}
