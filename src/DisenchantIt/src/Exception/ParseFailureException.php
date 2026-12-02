<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Exception;

use ItPack\DisenchantIt\Contract\DisenchantItExceptionInterface;
use RuntimeException;
use Throwable;

/**
 * Thrown when the parser reports a syntax or unrecoverable parse error.
 * The previous exception can contain source details and must be treated as sensitive.
 *
 * @see \ItPack\DisenchantIt\Adapter\Detection\Detector
 */
final class ParseFailureException extends RuntimeException implements DisenchantItExceptionInterface
{
    public function __construct(int $code = 0, ?Throwable $previous = null)
    {
        parent::__construct(
            'Source could not be parsed into an AST.',
            $code,
            $previous,
        );
    }
}
