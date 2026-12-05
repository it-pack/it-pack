<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Exception;

use ItPack\DisenchantIt\Contract\DisenchantItExceptionInterface;
use RuntimeException;
use Throwable;

/**
 * Thrown when a SemConv registry source cannot be parsed or fails validation.
 * The previous exception can contain source details and must be treated as sensitive.
 */
final class InvalidSemConvRegistryException extends RuntimeException implements DisenchantItExceptionInterface
{
    public function __construct(string $message, int $code = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
