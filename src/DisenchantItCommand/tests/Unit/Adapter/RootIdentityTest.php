<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use ItPack\DisenchantItCommand\Adapter\RootIdentity;
use ItPack\DisenchantItCommand\Contract\PathException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RootIdentity::class)]
final class RootIdentityTest extends TestCase
{
    public function testAcceptsUnchangedRoot(): void
    {
        $directory = $this->makeDirectory();
        try {
            $stat = lstat($directory);
            self::assertIsArray($stat);
            $subject = new RootIdentity($stat['dev'], $stat['ino']);

            $subject->assertUnchanged($directory, 'Unsafe root.');
        } finally {
            rmdir($directory);
        }
    }

    public function testRejectsMissingRoot(): void
    {
        $subject = new RootIdentity(0, 0);

        $this->expectException(PathException::class);
        $this->expectExceptionMessage('Unsafe root.');
        $subject->assertUnchanged($this->basePath('missing'), 'Unsafe root.');
    }

    public function testRejectsNonCanonicalPath(): void
    {
        $directory = $this->makeDirectory();
        try {
            $stat = lstat($directory);
            self::assertIsArray($stat);
            $subject = new RootIdentity($stat['dev'], $stat['ino']);

            $this->expectException(PathException::class);
            $subject->assertUnchanged($directory . '/', 'Unsafe root.');
        } finally {
            rmdir($directory);
        }
    }

    public function testRejectsNonDirectory(): void
    {
        $file = $this->basePath('file');
        file_put_contents($file, 'x');
        try {
            $stat = lstat($file);
            self::assertIsArray($stat);
            $subject = new RootIdentity($stat['dev'], $stat['ino']);

            $this->expectException(PathException::class);
            $subject->assertUnchanged($file, 'Unsafe root.');
        } finally {
            unlink($file);
        }
    }

    public function testRejectsDeviceMismatch(): void
    {
        $directory = $this->makeDirectory();
        try {
            $stat = lstat($directory);
            self::assertIsArray($stat);
            $subject = new RootIdentity($stat['dev'] + 1, $stat['ino']);

            $this->expectException(PathException::class);
            $subject->assertUnchanged($directory, 'Unsafe root.');
        } finally {
            rmdir($directory);
        }
    }

    public function testRejectsInodeMismatch(): void
    {
        $directory = $this->makeDirectory();
        try {
            $stat = lstat($directory);
            self::assertIsArray($stat);
            $subject = new RootIdentity($stat['dev'], $stat['ino'] + 1);

            $this->expectException(PathException::class);
            $subject->assertUnchanged($directory, 'Unsafe root.');
        } finally {
            rmdir($directory);
        }
    }

    private function makeDirectory(): string
    {
        $path = $this->basePath('dir');
        mkdir($path);

        return $path;
    }

    private function basePath(string $suffix): string
    {
        return sys_get_temp_dir() . '/rootidentity_' . bin2hex(random_bytes(8)) . '_' . $suffix;
    }
}
