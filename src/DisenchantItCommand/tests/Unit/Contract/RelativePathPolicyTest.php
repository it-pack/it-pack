<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use ItPack\DisenchantItCommand\ValueObject\RelativePathPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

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
