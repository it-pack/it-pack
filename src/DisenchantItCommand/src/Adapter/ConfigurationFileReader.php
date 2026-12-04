<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use ItPack\ConfigureIt\Contract\ConfigurationReaderInterface;
use ItPack\ConfigureIt\Contract\ValueObject\ConfigurationResourceInterface;
use ItPack\ConfigureIt\ValueObject\Format;
use RuntimeException;

final readonly class ConfigurationFileReader implements ConfigurationReaderInterface
{
    public function __construct(private string $path)
    {
    }

    public function supports(ConfigurationResourceInterface $resource): bool
    {
        return $resource->uri() === 'file' && $resource->format() === Format::JSON;
    }

    public function read(ConfigurationResourceInterface $resource): string
    {
        $path = $this->path;
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0o170000) !== 0o100000 || !is_readable($path)) {
            throw new RuntimeException('Unable to read configuration.');
        }
        $handle = @fopen($path, 'rnb');
        if ($handle === false) {
            throw new RuntimeException('Unable to read configuration.');
        }
        try {
            return $this->readOpenedFile($handle, $stat);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param resource $handle
     * @param array<int|string, int> $stat
     */
    private function readOpenedFile(mixed $handle, array $stat): string
    {
        $opened = fstat($handle);
        if ($opened === false || ($opened['mode'] & 0o170000) !== 0o100000
            || $opened['dev'] !== $stat['dev'] || $opened['ino'] !== $stat['ino']) {
            throw new RuntimeException('Unable to read configuration.');
        }

        return $this->readContents($handle);
    }

    /** @param resource $handle */
    private function readContents(mixed $handle): string
    {
        $raw = stream_get_contents($handle, ConfigurationSize::MAX_BYTES + 1);
        if ($raw === false || strlen($raw) > ConfigurationSize::MAX_BYTES) {
            throw new RuntimeException('Unable to read configuration.');
        }

        return $raw;
    }
}
