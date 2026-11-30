<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use ItPack\DisenchantItCommand\Adapter\ConfigurationSize;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConfigurationSize::class)]
final class ConfigurationSizeTest extends TestCase
{
    public function testMaxBytesIsPositive(): void
    {
        self::assertSame(262144, ConfigurationSize::MAX_BYTES);
    }
}
