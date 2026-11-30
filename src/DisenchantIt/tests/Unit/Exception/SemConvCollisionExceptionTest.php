<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Exception;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Exception\SemConvCollisionException;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;

#[CoversClass(SemConvCollisionException::class)]
final class SemConvCollisionExceptionTest extends Unit
{
    public function testExceptionListsConflictingNames(): void
    {
        $e = new SemConvCollisionException(conflictingNames: ['FOO', 'BAR']);

        $this->assertStringContainsString('FOO', $e->getMessage());
        $this->assertStringContainsString('BAR', $e->getMessage());
        $this->assertSame(0, $e->getCode());
    }

    public function testPreviousThrowableIsPreserved(): void
    {
        $prev = new RuntimeException('boom');
        $e = new SemConvCollisionException(conflictingNames: ['X'], previous: $prev);

        $this->assertSame($prev, $e->getPrevious());
    }
}
