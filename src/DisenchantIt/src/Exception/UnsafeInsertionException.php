<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Exception;

use ItPack\DisenchantIt\Contract\DisenchantItExceptionInterface;
use RuntimeException;

final class UnsafeInsertionException extends RuntimeException implements DisenchantItExceptionInterface
{
    public function __construct(string $name)
    {
        parent::__construct(sprintf('Cannot safely insert declarations into type %s.', $name));
    }
}
