<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use ItPack\ConfigureIt\Contract\ConfigurationSourceInterface;
use ItPack\ConfigureIt\ValueObject\ConfigurationResource;
use ItPack\ConfigureIt\ValueObject\Format;
use ItPack\DisenchantItCommand\ValueObject\ConfigurationLimits;
use RuntimeException;

final readonly class ConfigurationFileSource implements ConfigurationSourceInterface
{
    public function __construct(private string $directory, private ?string $file)
    {
    }

    public function discover(): iterable
    {
        $name = $this->file ?? 'disenchant.json';
        $this->validateName($name);
        $path = str_starts_with($name, '/') ? $name : $this->directory . '/' . $name;
        clearstatcache(true, $path);
        if (@lstat($path) === false) {
            if ($this->file === null) {
                return;
            }
            throw new RuntimeException('Unable to read configuration.');
        }

        yield new ConfigurationResource('file', Format::JSON);
    }

    private function validateName(string $name): void
    {
        if (!is_dir($this->directory) || !is_readable($this->directory)) {
            throw new RuntimeException('Unable to read configuration.');
        }
        $this->validateFileName($name);
        if (!str_ends_with($name, '.json')) {
            throw new RuntimeException('Unable to read configuration.');
        }
    }

    private function validateFileName(string $name): void
    {
        if ($name === '' || strlen($name) > ConfigurationLimits::PATH_MAX_BYTES
            || preg_match('/[\x00-\x1f\x7f]/', $name) !== 0 || str_contains($name, '://')) {
            throw new RuntimeException('Unable to read configuration.');
        }
    }
}
