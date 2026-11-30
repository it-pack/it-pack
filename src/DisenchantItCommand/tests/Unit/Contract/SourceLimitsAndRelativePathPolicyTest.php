<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Contract\SourceLimits;
use ItPack\DisenchantItCommand\ValueObject\RelativePathPolicy;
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

#[CoversClass(RelativePathPolicy::class)]
final class RelativePathPolicyTest extends TestCase
{
    public function testValidRelativePaths(): void
    {
        self::assertTrue(RelativePathPolicy::isValid('src/file.php'));
        self::assertTrue(RelativePathPolicy::isValid('src'));
        self::assertTrue(RelativePathPolicy::isValid('a/b/c.php'));
    }

    public function testRejectsTraversal(): void
    {
        self::assertFalse(RelativePathPolicy::isValid('../secret'));
        self::assertFalse(RelativePathPolicy::isValid('src/../../etc/passwd'));
    }

    public function testRejectsAbsolutePaths(): void
    {
        self::assertFalse(RelativePathPolicy::isValid('/etc/passwd'));
    }

    public function testRejectsBackslashRoot(): void
    {
        self::assertFalse(RelativePathPolicy::isValid('\\secret'));
    }

    public function testRejectsControlCharacters(): void
    {
        self::assertFalse(RelativePathPolicy::isValid("src/\x00file.php"));
        self::assertFalse(RelativePathPolicy::isValid("src/\x1bfile.php"));
    }

    public function testRejectsWindowsStylePaths(): void
    {
        self::assertFalse(RelativePathPolicy::isValid('C:\\secret'));
    }

    public function testRejectsEmptyPath(): void
    {
        self::assertFalse(RelativePathPolicy::isValid(''));
    }

    public function testRejectsSchemeUrls(): void
    {
        self::assertFalse(RelativePathPolicy::isValid('http://example.com'));
        self::assertFalse(RelativePathPolicy::isValid('file:///etc/passwd'));
    }
}
