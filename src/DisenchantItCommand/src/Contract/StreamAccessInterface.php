<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

interface StreamAccessInterface
{
    /**
     * @param string $path
     * @param string $mode
     * @return resource|false
     */
    public function open(string $path, string $mode): mixed;

    /**
     * @param resource $stream
     * @param string $data
     * @return int|false
     */
    public function write(mixed $stream, string $data): mixed;

    /**
     * @param resource $stream
     * @return bool
     */
    public function flush(mixed $stream): bool;

    /**
     * @param resource $stream
     * @return bool
     */
    public function close(mixed $stream): bool;
}
