<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Exception;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Exception\DuplicateConstantException;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;

#[CoversClass(DuplicateConstantException::class)]
final class DuplicateConstantExceptionTest extends Unit
{
    public function testExceptionCarriesClassAndConstantName(): void
    {
        $e = new DuplicateConstantException(constantName: 'FOO', className: 'C');

        $this->assertStringContainsString('C::FOO', $e->getMessage());
        $this->assertStringContainsString('already exists', $e->getMessage());
        $this->assertSame(0, $e->getCode());
    }

    public function testPreviousThrowableIsPreserved(): void
    {
        $prev = new RuntimeException('boom');
        $e = new DuplicateConstantException(constantName: 'FOO', className: 'C', previous: $prev);

        $this->assertSame($prev, $e->getPrevious());
    }
}
