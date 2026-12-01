<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use ItPack\DisenchantItCommand\Contract\StreamAccessInterface;

final readonly class DefaultStreamAccess implements StreamAccessInterface
{
    /**
     * @param string $path
     * @param string $mode
     * @return resource|false
     */
    public function open(string $path, string $mode): mixed
    {
        return @fopen($path, $mode);
    }

    /**
     * @param resource $stream
     * @param string $data
     * @return int|false
     */
    public function write(mixed $stream, string $data): mixed
    {
        return @fwrite($stream, $data);
    }

    /**
     * @param resource $stream
     * @return bool
     */
    public function flush(mixed $stream): bool
    {
        return @fflush($stream);
    }

    /**
     * @param resource $stream
     * @return bool
     */
    public function close(mixed $stream): bool
    {
        return @fclose($stream);
    }
}
