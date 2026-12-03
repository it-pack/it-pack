<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Contract\InitialConfigurationWriterInterface;
use ItPack\DisenchantItCommand\Contract\StreamAccessInterface;
use RuntimeException;

final readonly class InitialConfigurationWriter implements InitialConfigurationWriterInterface
{
    public function __construct(private StreamAccessInterface $streamAccess)
    {
    }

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
        $stream = $this->streamAccess->open($path, 'xb');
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
                "output": {"format": "text", "includeSourceDetails": false,
                    "maxFindings": 10000, "maxReportBytes": 10485760,
                    "maxDiagnostics": 1000, "maxRecorderEvents": 10000},
                "verification": {"syntax": false},
                "semconv": {"enabled": false, "path": null}
            }
            JSON;
        $contents .= "\n";
        $written = $this->streamAccess->write($stream, $contents);
        $flushed = $this->streamAccess->flush($stream);
        $closed = $this->streamAccess->close($stream);
        if ($written !== strlen($contents) || !$flushed || !$closed) {
            @unlink($path);
            throw new RuntimeException('Cannot write configuration.');
        }
    }
}
