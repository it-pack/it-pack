<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Contract\SourceLimits;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SourceLimits::class)]
final class SourceLimitsTest extends TestCase
{
    public function testDefaultLimitsAreValid(): void
    {
        $limits = new SourceLimits();
        self::assertSame(10000, $limits->maxFiles);
        self::assertSame(1000000, $limits->maxFileBytes);
        self::assertSame(104857600, $limits->maxTotalBytes);
        self::assertSame(100000, $limits->maxEntries);
    }

    public function testCustomLimitsAreValid(): void
    {
        $limits = new SourceLimits(10, 100, 200, 50);
        self::assertSame(10, $limits->maxFiles);
        self::assertSame(100, $limits->maxFileBytes);
        self::assertSame(200, $limits->maxTotalBytes);
        self::assertSame(50, $limits->maxEntries);
    }

    public function testZeroMaxFilesIsInvalid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SourceLimits(maxFiles: 0);
    }

    public function testZeroMaxFileBytesIsInvalid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SourceLimits(maxFileBytes: 0);
    }

    public function testOverLimitFileBytesIsInvalid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SourceLimits(maxFileBytes: 1000001);
    }
}
