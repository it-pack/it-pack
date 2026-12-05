<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\ValueObject;

/**
 * Single source of truth for the default configuration values.
 *
 * Both the resolved configuration default layer and the `init` template are
 * derived here so they cannot drift apart. The generated `init` file writes
 * `paths` as `["src"]`; implicit paths are based on the invocation directory,
 * while paths supplied by a configuration file are relative to that file.
 */
final readonly class ConfigurationDefaults
{
    /**
     * @return array{version: int, paths: list<string>, exclude: list<string>, minOccurrences: int,
     *     promotion: array{fqcn: bool, flagSets: bool, backedEnums: bool}, output: array{format: string, includeSourceDetails: bool,
     *     maxFindings: int, maxReportBytes: int, maxDiagnostics: int, maxRecorderEvents: int},
     *     verification: array{syntax: bool}, semconv: array{enabled: bool, path: null}}
     */
    public static function init(): array
    {
        return [
            'version' => 1,
            'paths' => ['src'],
            'exclude' => [],
            'minOccurrences' => 1,
            'promotion' => ['fqcn' => false, 'flagSets' => true, 'backedEnums' => true],
            'output' => [
                'format' => 'text',
                'includeSourceDetails' => false,
                'maxFindings' => 10000,
                'maxReportBytes' => 10485760,
                'maxDiagnostics' => 1000,
                'maxRecorderEvents' => 10000,
            ],
            'verification' => ['syntax' => false],
            'semconv' => ['enabled' => false, 'path' => null],
        ];
    }

}
