<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Exception;

use ItPack\DisenchantIt\Contract\DisenchantItExceptionInterface;
use RuntimeException;

final class ReplacementMismatchException extends RuntimeException implements DisenchantItExceptionInterface
{
    public function __construct(int $line)
    {
        parent::__construct('Replacement does not match source at line ' . $line . '.');
    }
}
