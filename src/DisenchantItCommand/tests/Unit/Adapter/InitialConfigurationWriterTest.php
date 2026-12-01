<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use InvalidArgumentException;
use ItPack\DisenchantItCommand\Adapter\InitialConfigurationWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(InitialConfigurationWriter::class)]
final class InitialConfigurationWriterTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function relativeSymlinks(): iterable
    {
        yield 'destination' => ['link'];
        yield 'component' => ['link/nested'];
        yield 'dot suffix' => ['link/.'];
    }

    #[DataProvider('relativeSymlinks')]
    #[CodeceptionDataProvider('relativeSymlinks')]
    public function testRejectsRelativeSymlinkComponents(string $destination): void
    {
        $cwd = getcwd();
        self::assertIsString($cwd);
        $root = sys_get_temp_dir() . '/init-writer-' . bin2hex(random_bytes(8));
        mkdir($root);
        mkdir($root . '/target');
        mkdir($root . '/target/nested');
        symlink('target', $root . '/link');
        try {
            self::assertTrue(chdir($root));
            try {
                new InitialConfigurationWriter()->write($destination);
                self::fail('Symlink destination was accepted.');
            } catch (InvalidArgumentException) {
                self::assertFileDoesNotExist($root . '/target/disenchant.json');
                self::assertFileDoesNotExist($root . '/target/nested/disenchant.json');
            }
        } finally {
            chdir($cwd);
            unlink($root . '/link');
            rmdir($root . '/target/nested');
            rmdir($root . '/target');
            rmdir($root);
        }
    }

    public function testCreatesConfigurationInRelativeDirectory(): void
    {
        $cwd = getcwd();
        self::assertIsString($cwd);
        $root = sys_get_temp_dir() . '/init-writer-' . bin2hex(random_bytes(8));
        mkdir($root);
        mkdir($root . '/target');
        try {
            self::assertTrue(chdir($root));
            new InitialConfigurationWriter()->write('target');
            self::assertFileExists($root . '/target/disenchant.json');
        } finally {
            chdir($cwd);
            @unlink($root . '/target/disenchant.json');
            rmdir($root . '/target');
            rmdir($root);
        }
    }
}
