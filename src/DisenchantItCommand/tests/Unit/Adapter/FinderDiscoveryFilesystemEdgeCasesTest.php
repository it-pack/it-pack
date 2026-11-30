<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use ItPack\DisenchantItCommand\Adapter\FinderDiscoveryFilesystem;
use ItPack\DisenchantItCommand\Contract\InputLimitException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Finder\Finder;

#[CoversClass(FinderDiscoveryFilesystem::class)]
final class FinderDiscoveryFilesystemEdgeCasesTest extends TestCase
{
    public function testRootStatNotDirectoryThrowsRuntimeException(): void
    {
        $temporary = tempnam(sys_get_temp_dir(), 'finder-');
        self::assertIsString($temporary);
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Invalid discovery root.');
            new FinderDiscoveryFilesystem($temporary, static fn (): Finder => new Finder());
        } finally {
            @unlink($temporary);
        }
    }

    public function testInspectRootReturnsDirectory(): void
    {
        $root = sys_get_temp_dir() . '/finder-other-' . bin2hex(random_bytes(8));
        mkdir($root);
        try {
            $filesystem = new FinderDiscoveryFilesystem($root, static fn (): Finder => new Finder());
            $result = $filesystem->inspect('');
            self::assertSame(['type' => 'directory', 'size' => 0], $result);
        } finally {
            rmdir($root);
        }
    }

    public function testChildrenNotADirectoryThrowsRuntimeException(): void
    {
        $root = sys_get_temp_dir() . '/finder-children-' . bin2hex(random_bytes(8));
        mkdir($root);
        file_put_contents($root . '/file.txt', 'x');
        try {
            $filesystem = new FinderDiscoveryFilesystem($root, static fn (): Finder => new Finder());
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Invalid discovery directory.');
            $filesystem->children('file.txt', 10);
        } finally {
            @unlink($root . '/file.txt');
            rmdir($root);
        }
    }

    public function testChildrenEntryLimitExceededThrowsInputLimitException(): void
    {
        $root = sys_get_temp_dir() . '/finder-limit-' . bin2hex(random_bytes(8));
        mkdir($root);
        file_put_contents($root . '/a.php', 'x');
        try {
            $filesystem = new FinderDiscoveryFilesystem($root, static function () use ($root): Finder {
                $finder = new Finder();
                $finder->in($root);
                return $finder;
            });
            $this->expectException(InputLimitException::class);
            $filesystem->children('', 0);
        } finally {
            @unlink($root . '/a.php');
            rmdir($root);
        }
    }

    public function testChildrenMissingPathThrowsRuntimeException(): void
    {
        $root = sys_get_temp_dir() . '/finder-notfound-' . bin2hex(random_bytes(8));
        mkdir($root);
        try {
            $filesystem = new FinderDiscoveryFilesystem($root, static fn (): Finder => new Finder());
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Discovery path is missing or inaccessible.');
            $filesystem->children('nonexistent', 10);
        } finally {
            rmdir($root);
        }
    }
}
