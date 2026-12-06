<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Exception;

use ItPack\DisenchantIt\Contract\DisenchantItExceptionInterface;
use RuntimeException;

final class AmbiguousClassNameException extends RuntimeException implements DisenchantItExceptionInterface
{
    public function __construct(string $name)
    {
        parent::__construct(
            sprintf(
                'Cannot resolve insertion target %s: multiple types have that name.',
                $name,
            ),
        );
    }
}
