<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Exception;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Exception\SourceTooLargeException;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;

#[CoversClass(SourceTooLargeException::class)]
final class SourceTooLargeExceptionTest extends Unit
{
    public function testExceptionReportsBytesAndLimit(): void
    {
        $e = new SourceTooLargeException(actualBytes: 5000, maxBytes: 4096);

        $this->assertStringContainsString('5000', $e->getMessage());
        $this->assertStringContainsString('4096', $e->getMessage());
        $this->assertSame(0, $e->getCode());
    }

    public function testPreviousThrowableIsPreserved(): void
    {
        $prev = new RuntimeException('boom');
        $e = new SourceTooLargeException(actualBytes: 100, maxBytes: 50, previous: $prev);

        $this->assertSame($prev, $e->getPrevious());
    }
}
