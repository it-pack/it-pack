<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Contract\InitialConfigurationWriterInterface;
use ItPack\DisenchantItCommand\Contract\StreamAccessInterface;
use ItPack\DisenchantItCommand\ValueObject\ConfigurationDefaults;
use RuntimeException;
use Throwable;

final readonly class InitialConfigurationWriter implements InitialConfigurationWriterInterface
{
    public function __construct(private StreamAccessInterface $streamAccess)
    {
    }

    public function write(string $directory): void
    {
        $this->assertValidDirectory($directory);
        $this->assertNoSymlinkComponents($directory);

        $path = rtrim($directory, '/') . '/disenchant.json';
        if (is_link($path)) {
            throw new RuntimeException('Cannot create configuration.');
        }
        $contents = $this->buildContents();
        $stream = $this->streamAccess->open($path, 'xb');
        if ($stream === false) {
            throw new RuntimeException('Cannot create configuration.');
        }
        $failure = $this->writeStream($stream, $contents);
        if ($failure !== null) {
            $this->discard($path);

            throw $failure;
        }
    }

    private function assertValidDirectory(string $directory): void
    {
        if ($directory === '' || str_contains($directory, "\0") || str_contains($directory, '://')
            || !is_dir($directory)) {
            throw new InvalidArgumentException('Invalid destination directory.');
        }
    }

    private function assertNoSymlinkComponents(string $directory): void
    {
        $componentPath = str_starts_with($directory, '/') ? '/' : '';
        foreach (explode('/', $directory) as $component) {
            $componentPath = $this->checkComponent($componentPath, $component);
        }
    }

    private function checkComponent(string $componentPath, string $component): string
    {
        if ($component === '') {
            return $componentPath;
        }
        $componentPath = $componentPath === '' ? $component : rtrim($componentPath, '/') . '/' . $component;
        if (is_link($componentPath)) {
            throw new InvalidArgumentException('Invalid destination directory.');
        }

        return $componentPath;
    }

    private function buildContents(): string
    {
        return json_encode(ConfigurationDefaults::init());
    }

    /**
     * @param resource $stream
     * @return ?Throwable
     */
    private function writeStream(mixed $stream, string $contents): ?Throwable
    {
        return $this->closeStream(
            $stream,
            $this->writeAndFlush($stream, $contents)
        );
    }

    /**
     * @param resource $stream
     * @return ?Throwable
     */
    private function writeAndFlush(mixed $stream, string $contents): ?Throwable
    {
        try {
            $this->writeAll($stream, $contents);
            $this->flushStream($stream);
        } catch (Throwable $exception) {
            return $exception;
        }

        return null;
    }

    /** @param resource $stream */
    private function writeAll(mixed $stream, string $contents): void
    {
        if ($this->streamAccess->write($stream, $contents) !== strlen($contents)) {
            throw new RuntimeException('Cannot write configuration.');
        }
    }

    /** @param resource $stream */
    private function flushStream(mixed $stream): void
    {
        if (!$this->streamAccess->flush($stream)) {
            throw new RuntimeException('Cannot write configuration.');
        }
    }

    /**
     * @param resource $stream
     * @param ?Throwable $failure
     */
    private function closeStream(mixed $stream, ?Throwable $failure): ?Throwable
    {
        try {
            /** @noinspection NotOptimalIfConditionsInspection */
            if (!$this->streamAccess->close($stream) && $failure === null) {
                return new RuntimeException('Cannot write configuration.');
            }
        } catch (Throwable $exception) {
            return $failure ?? $exception;
        }

        return $failure;
    }

    private function discard(string $path): void
    {
        try {
            @unlink($path);
        } catch (Throwable) {
            // Cleanup must not mask the original failure.
        }
    }
}
