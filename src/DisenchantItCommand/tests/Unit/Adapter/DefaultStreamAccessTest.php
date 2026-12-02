<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use ItPack\DisenchantItCommand\Adapter\DefaultStreamAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DefaultStreamAccess::class)]
final class DefaultStreamAccessTest extends TestCase
{
    public function testWritesFlushesAndClosesStream(): void
    {
        $access = new DefaultStreamAccess();
        $stream = $access->open('php://temp', 'w+');
        self::assertIsResource($stream);
        self::assertSame(7, $access->write($stream, 'content'));
        self::assertTrue($access->flush($stream));
        rewind($stream);
        self::assertSame('content', stream_get_contents($stream));
        self::assertTrue($access->close($stream));
    }

    public function testOpeningMissingFileFails(): void
    {
        $access = new DefaultStreamAccess();
        self::assertFalse($access->open('/nonexistent-disenchant-test/path', 'r'));
    }
}
