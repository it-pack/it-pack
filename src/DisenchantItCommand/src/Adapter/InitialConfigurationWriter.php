<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Contract\InitialConfigurationWriterInterface;
use RuntimeException;

final readonly class InitialConfigurationWriter implements InitialConfigurationWriterInterface
{
    public function write(string $directory): void
    {
        if ($directory === '' || str_contains($directory, "\0") || str_contains($directory, '://')
            || !is_dir($directory)) {
            throw new InvalidArgumentException('Invalid destination directory.');
        }

        $componentPath = str_starts_with($directory, '/') ? '/' : '';
        foreach (explode('/', $directory) as $component) {
            if ($component === '') {
                continue;
            }
            $componentPath = $componentPath === '' ? $component : rtrim($componentPath, '/') . '/' . $component;
            if (is_link($componentPath)) {
                throw new InvalidArgumentException('Invalid destination directory.');
            }
        }

        $path = rtrim($directory, '/') . '/disenchant.json';
        if (is_link($path)) {
            throw new RuntimeException('Cannot create configuration.');
        }
        $stream = @fopen($path, 'xb');
        if ($stream === false) {
            throw new RuntimeException('Cannot create configuration.');
        }
        $contents = <<<'JSON'
            {
                "version": 1,
                "paths": ["src"],
                "exclude": [],
                "minOccurrences": 1,
                "promotion": {"fqcn": false},
                "output": {"format": "text", "includeSourceDetails": false},
                "verification": {"syntax": false},
                "semconv": {"enabled": false, "path": null}
            }
            JSON;
        $contents .= "\n";
        $written = @fwrite($stream, $contents);
        $flushed = @fflush($stream);
        $closed = @fclose($stream);
        if ($written !== strlen($contents) || !$flushed || !$closed) {
            throw new RuntimeException('Cannot write configuration.');
        }
    }
}
