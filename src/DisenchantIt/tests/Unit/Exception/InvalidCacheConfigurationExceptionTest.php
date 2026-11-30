<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Exception;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Exception\InvalidCacheConfigurationException;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use ValueError;

#[CoversClass(InvalidCacheConfigurationException::class)]
final class InvalidCacheConfigurationExceptionTest extends Unit
{
    public function testExceptionCarriesMessageAndCode(): void
    {
        $e = new InvalidCacheConfigurationException(maxEntries: 0);

        $this->assertSame('ParsedSourceCache maxEntries must be at least 1, got 0.', $e->getMessage());
        $this->assertSame(0, $e->getCode());
        $this->assertInstanceOf(ValueError::class, $e);
    }

    public function testPreviousThrowableIsPreserved(): void
    {
        $prev = new RuntimeException('boom');
        $e = new InvalidCacheConfigurationException(maxEntries: 0, previous: $prev);

        $this->assertSame($prev, $e->getPrevious());
    }
}
