<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Exception;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Exception\VerificationException;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;

#[CoversClass(VerificationException::class)]
final class VerificationExceptionTest extends Unit
{
    public function testExceptionDefaultsToEmptyMessage(): void
    {
        $e = new VerificationException();

        $this->assertSame('', $e->getMessage());
        $this->assertSame(0, $e->getCode());
    }

    public function testMessageCodeAndPreviousAreOptional(): void
    {
        $prev = new RuntimeException('boom');
        $e = new VerificationException(message: 'lint failed', code: 1, previous: $prev);

        $this->assertSame('lint failed', $e->getMessage());
        $this->assertSame(1, $e->getCode());
        $this->assertSame($prev, $e->getPrevious());
    }
}
