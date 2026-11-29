<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use InvalidArgumentException;
use ItPack\ConfigureIt\Contract\ConfigurationNodeInterface;
use ItPack\ConfigureIt\Core\ConfigurationDocumentFactory;
use ItPack\ConfigureIt\Core\ConfigurationPipeline;
use ItPack\ConfigureIt\ValueObject\Format;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use RuntimeException;

/** Safe boundary around ConfigureIt's merge pipeline. */
final readonly class ConfigurationResolver implements ConfigurationResolverInterface
{
    public function resolve(string $directory, ?string $file, array $environment = [], ?array $paths = null, ?array $excludes = null): array
    {
        if (!str_starts_with($directory, '/') || str_contains($directory, "\0")) {
            throw new InvalidArgumentException('Invalid configuration.');
        }
        $defaults = [
            'version' => 1,
            'paths' => [$directory . '/src'],
            'exclude' => [],
            'minOccurrences' => 1,
            'promotion' => ['fqcn' => false],
            'output' => ['format' => 'text', 'includeSourceDetails' => false],
            'verification' => ['syntax' => false],
            'semconv' => ['enabled' => false, 'path' => null],
        ];
        // Opening a pathname safely requires a dedicated platform-specific adapter.
        if ($file !== null || !is_dir($directory) || !is_readable($directory)) {
            throw new RuntimeException('Configuration file loading is unavailable.');
        }
        $defaultPath = $directory . '/disenchant.json';
        clearstatcache(true, $defaultPath);
        if (@lstat($defaultPath) !== false) {
            throw new RuntimeException('Configuration file loading is unavailable.');
        }
        $env = [];
        foreach ($environment as $key => $value) {
            if ($key === 'DISENCHANT_MIN_OCCURRENCES') {
                if (preg_match('/^[1-9][0-9]{0,5}$/D', $value) !== 1) {
                    throw new InvalidArgumentException('Invalid configuration.');
                }
                $env['minOccurrences'] = (int) $value;
            } elseif ($key === 'DISENCHANT_VERIFY_SYNTAX') {
                if ($value !== 'true' && $value !== 'false') {
                    throw new InvalidArgumentException('Invalid configuration.');
                }
                $env['verification'] = ['syntax' => $value === 'true'];
            } else {
                throw new InvalidArgumentException('Invalid configuration.');
            }
        }
        $cli = [];
        if ($paths !== null) {
            $cli['paths'] = $this->pathList($paths, $directory, true);
        }
        if ($excludes !== null) {
            $cli['exclude'] = $this->pathList($excludes, $directory, false);
        }
        $factory = new ConfigurationDocumentFactory();
        $documents = [];
        foreach (['default' => $defaults, 'environment' => $env, 'cli' => $cli] as $origin => $data) {
            $documents[] = $factory->build($data, Format::JSON, $origin);
        }
        $graph = new ConfigurationPipeline()->run($documents);
        $origins = array_map(fn (ConfigurationNodeInterface $node): string => $node->source(), $graph->nodes());

        return ['values' => $graph->toArray(), 'origins' => $origins];
    }

    /** @return list<string> */
    private function pathList(mixed $value, string $base, bool $absolute): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 1000) {
            throw new InvalidArgumentException('Invalid configuration.');
        }
        $result = [];
        foreach ($value as $path) {
            if (!is_string($path) || $path === '' || strlen($path) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $path) !== 0 || str_contains($path, '://')) {
                throw new InvalidArgumentException('Invalid configuration.');
            }
            $result[] = $absolute && !str_starts_with($path, '/') ? $base . '/' . $path : $path;
        }

        return $result;
    }
}
