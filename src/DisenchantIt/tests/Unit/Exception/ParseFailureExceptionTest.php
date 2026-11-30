<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Exception;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Exception\ParseFailureException;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;

#[CoversClass(ParseFailureException::class)]
final class ParseFailureExceptionTest extends Unit
{
    public function testExceptionHasDefaultMessage(): void
    {
        $e = new ParseFailureException();

        $this->assertSame('Source could not be parsed into an AST.', $e->getMessage());
        $this->assertSame(0, $e->getCode());
    }

    public function testCodeAndPreviousAreOptional(): void
    {
        $prev = new RuntimeException('boom');
        $e = new ParseFailureException(code: 42, previous: $prev);

        $this->assertSame(42, $e->getCode());
        $this->assertSame($prev, $e->getPrevious());
    }
}
