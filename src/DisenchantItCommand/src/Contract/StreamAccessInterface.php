<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

interface StreamAccessInterface
{
    /**
     * @return resource|false
     */
    public function open(string $path, string $mode): mixed;

    /**
     * @param resource $stream
     * @return int|false
     */
    public function write(mixed $stream, string $data): mixed;

    /**
     * @param resource $stream
     */
    public function flush(mixed $stream): bool;

    /**
     * @param resource $stream
     */
    public function close(mixed $stream): bool;
}
