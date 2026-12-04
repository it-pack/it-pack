<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use InvalidArgumentException;
use ItPack\DisenchantItCommand\Adapter\DefaultStreamAccess;
use ItPack\DisenchantItCommand\Adapter\InitialConfigurationWriter;
use ItPack\DisenchantItCommand\Contract\StreamAccessInterface;
use ItPack\DisenchantItCommand\ValueObject\ConfigurationDefaults;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(InitialConfigurationWriter::class)]
final class InitialConfigurationWriterTest extends TestCase
{
    public function testRejectsInvalidDirectoryBeforeOpening(): void
    {
        $access = $this->createMock(StreamAccessInterface::class);
        $access->expects($this->never())->method('open');
        $this->expectException(InvalidArgumentException::class);
        new InitialConfigurationWriter($access)->write('');
    }

    public function testRejectsExistingConfigurationSymlink(): void
    {
        $directory = sys_get_temp_dir() . '/init-writer-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory));
        try {
            self::assertTrue(symlink('missing', $directory . '/disenchant.json'));
            $access = $this->createMock(StreamAccessInterface::class);
            $access->expects($this->never())->method('open');
            $this->expectException(RuntimeException::class);
            new InitialConfigurationWriter($access)->write($directory);
        } finally {
            @unlink($directory . '/disenchant.json');
            rmdir($directory);
        }
    }

    public function testReportsOpenFailure(): void
    {
        $access = $this->createMock(StreamAccessInterface::class);
        $access->method('open')->willReturn(false);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot create configuration.');
        new InitialConfigurationWriter($access)->write(sys_get_temp_dir());
    }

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
                new InitialConfigurationWriter(new DefaultStreamAccess())->write($destination);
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
            new InitialConfigurationWriter(new DefaultStreamAccess())->write('target');
            self::assertFileExists($root . '/target/disenchant.json');
            $contents = file_get_contents($root . '/target/disenchant.json');
            self::assertIsString($contents);
            self::assertSame(ConfigurationDefaults::init(), json_decode($contents, true, 512, JSON_THROW_ON_ERROR));
        } finally {
            chdir($cwd);
            @unlink($root . '/target/disenchant.json');
            rmdir($root . '/target');
            rmdir($root);
        }
    }

    public function testFailedWriteRemovesPartialConfiguration(): void
    {
        $directory = sys_get_temp_dir() . '/init-writer-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $path = $directory . '/disenchant.json';

        $streamAccess = $this->createMock(StreamAccessInterface::class);
        $streamAccess
            ->method('open')
            ->willReturnCallback(
                /** @param string $path @param string $mode @return resource|false */
                fn (string $path, string $mode): mixed => @fopen($path, 'cb+'),
            );
        $streamAccess->method('write')->willReturn(0);
        $streamAccess->method('flush')->willReturn(true);
        $streamAccess->method('close')->willReturn(true);

        try {
            $writer = new InitialConfigurationWriter($streamAccess);
            try {
                $writer->write($directory);
                self::fail('Expected write to fail.');
            } catch (RuntimeException $e) {
                self::assertSame('Cannot write configuration.', $e->getMessage());
            }

            self::assertFileDoesNotExist($path);
        } finally {
            @unlink($path);
            rmdir($directory);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function streamFailures(): iterable
    {
        yield 'write throws' => ['write', true];
        yield 'flush throws' => ['flush', true];
        yield 'close throws' => ['close', true];
        yield 'write returns short count' => ['write', false];
        yield 'flush returns false' => ['flush', false];
        yield 'close returns false' => ['close', false];
    }

    #[DataProvider('streamFailures')]
    #[CodeceptionDataProvider('streamFailures')]
    public function testStreamFailuresCloseAndRemovePartialFile(string $stage, bool $throws): void
    {
        $directory = sys_get_temp_dir() . '/init-writer-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $path = $directory . '/disenchant.json';
        $failure = new RuntimeException('injected ' . $stage);
        $access = $this->createMock(StreamAccessInterface::class);
        $access->expects($this->once())->method('open')->with($path, 'xb')
            ->willReturnCallback(static fn (string $path, string $mode): mixed => fopen($path, $mode));
        $access->method('write')->willReturnCallback(static function ($stream, string $contents) use (
            $stage,
            $throws,
            $failure,
        ): int {
            if (!is_resource($stream)) {
                throw new RuntimeException('Invalid test stream.');
            }
            if (fwrite($stream, substr($contents, 0, 5)) !== 5) {
                throw new RuntimeException('Cannot write test fixture.');
            }
            if ($stage === 'write') {
                if ($throws) {
                    throw $failure;
                }
                return 5;
            }
            $written = fwrite($stream, substr($contents, 5));
            if ($written === false) {
                throw new RuntimeException('Cannot write test fixture.');
            }
            return 5 + $written;
        });
        $access->method('flush')->willReturnCallback(static function ($stream) use ($stage, $throws, $failure): bool {
            if (!is_resource($stream)) {
                throw new RuntimeException('Invalid test stream.');
            }
            if ($stage === 'flush') {
                if ($throws) {
                    throw $failure;
                }
                return false;
            }
            return fflush($stream);
        });
        $access->expects($this->once())->method('close')->willReturnCallback(
            static function ($stream) use ($stage, $throws, $failure): bool {
                if (!is_resource($stream)) {
                    throw new RuntimeException('Invalid test stream.');
                }
                fclose($stream);
                if ($stage === 'close') {
                    if ($throws) {
                        throw $failure;
                    }
                    return false;
                }
                return true;
            },
        );
        try {
            try {
                new InitialConfigurationWriter($access)->write($directory);
                self::fail('Expected stream failure.');
            } catch (RuntimeException $exception) {
                if ($throws) {
                    self::assertSame($failure, $exception);
                } else {
                    self::assertSame('Cannot write configuration.', $exception->getMessage());
                }
            }
            self::assertFileDoesNotExist($path);
        } finally {
            @unlink($path);
            rmdir($directory);
        }
    }

    public function testCloseExceptionDoesNotMaskWriteException(): void
    {
        $directory = sys_get_temp_dir() . '/init-writer-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $path = $directory . '/disenchant.json';
        $failure = new RuntimeException('write failed');
        $access = $this->createMock(StreamAccessInterface::class);
        $access->method('open')->willReturnCallback(
            static fn (string $path, string $mode): mixed => fopen($path, $mode),
        );
        $access->method('write')->willReturnCallback(static function ($stream) use ($failure): never {
            if (!is_resource($stream)) {
                throw new RuntimeException('Invalid test stream.');
            }
            if (fwrite($stream, 'partial') !== 7) {
                throw new RuntimeException('Cannot write test fixture.');
            }
            throw $failure;
        });
        $access->expects($this->once())->method('close')->willReturnCallback(static function ($stream): never {
            if (!is_resource($stream)) {
                throw new RuntimeException('Invalid test stream.');
            }
            fclose($stream);
            throw new RuntimeException('close failed');
        });
        try {
            try {
                new InitialConfigurationWriter($access)->write($directory);
                self::fail('Expected write failure.');
            } catch (RuntimeException $exception) {
                self::assertSame($failure, $exception);
            }
            self::assertFileDoesNotExist($path);
        } finally {
            @unlink($path);
            rmdir($directory);
        }
    }
}
