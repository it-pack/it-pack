<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use InvalidArgumentException;
use ItPack\ConfigureIt\Contract\ConfigurationDocumentFactoryInterface;
use ItPack\ConfigureIt\Contract\ConfigurationNodeInterface;
use ItPack\ConfigureIt\Contract\ConfigurationPipelineInterface;
use ItPack\ConfigureIt\ValueObject\Format;
use ItPack\DisenchantItCommand\Contract\ConfigurationJsonDecoderInterface;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use RuntimeException;
use stdClass;

/** Safe boundary around ConfigureIt's merge pipeline. */
final readonly class ConfigurationResolver implements ConfigurationResolverInterface
{
    public function __construct(
        private ConfigurationJsonDecoderInterface $decoder,
        private ConfigurationDocumentFactoryInterface $factory,
        private ConfigurationPipelineInterface $pipeline,
    ) {
    }

    public function resolve(
        string $directory,
        ?string $file,
        array $environment = [],
        ?array $paths = null,
        ?array $excludes = null,
    ): array {
        if (!str_starts_with($directory, '/')) {
            throw new InvalidArgumentException('Invalid configuration.');
        }
        $directory = $this->pathList([$directory], '/', true)[0];
        $defaults = [
            'version' => 1,
            'paths' => $this->pathList(['src'], $directory, true),
            'exclude' => [],
            'minOccurrences' => 1,
            'promotion' => ['fqcn' => false],
            'output' => ['format' => 'text', 'includeSourceDetails' => false, 'maxFindings' => 10000,
                'maxReportBytes' => 10485760, 'maxDiagnostics' => 1000, 'maxRecorderEvents' => 10000],
            'verification' => ['syntax' => false],
            'semconv' => ['enabled' => false, 'path' => null],
        ];
        $config = $this->loadFile($directory, $file);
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
            $cli['exclude'] = $this->pathList($excludes, $directory, false, true);
        }
        $documents = [];
        foreach (
            ['default' => $defaults, 'file' => $config, 'environment' => $env, 'cli' => $cli] as $origin => $data
        ) {
            $documents[] = $this->factory->build($data, Format::JSON, $origin);
        }
        $graph = $this->pipeline->run($documents);
        $origins = array_map(fn (ConfigurationNodeInterface $node): string => $node->source(), $graph->nodes());

        return ['values' => $graph->toArray(), 'origins' => $origins];
    }

    /** @return array<string, mixed> */
    private function loadFile(string $directory, ?string $file): array
    {
        if (!is_dir($directory) || !is_readable($directory)) {
            throw new RuntimeException('Unable to read configuration.');
        }
        $path = $file ?? 'disenchant.json';
        if ($path === '' || strlen($path) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $path) !== 0
            || str_contains($path, '://') || !str_ends_with($path, '.json')) {
            throw new RuntimeException('Unable to read configuration.');
        }
        $path = str_starts_with($path, '/') ? $path : $directory . '/' . $path;
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false && $file === null) {
            return [];
        }
        if ($stat === false || ($stat['mode'] & 0o170000) !== 0o100000 || !is_readable($path)) {
            throw new RuntimeException('Unable to read configuration.');
        }
        $handle = @fopen($path, 'rnb');
        if ($handle === false) {
            throw new RuntimeException('Unable to read configuration.');
        }
        try {
            $opened = fstat($handle);
            if ($opened === false || ($opened['mode'] & 0o170000) !== 0o100000
                || $opened['dev'] !== $stat['dev'] || $opened['ino'] !== $stat['ino']) {
                throw new RuntimeException('Unable to read configuration.');
            }
            $json = stream_get_contents($handle, ConfigurationSize::MAX_BYTES + 1);
            if ($json === false || strlen($json) > ConfigurationSize::MAX_BYTES) {
                throw new RuntimeException('Unable to read configuration.');
            }
        } finally {
            fclose($handle);
        }
        $data = [];
        foreach (get_object_vars($this->decoder->decode($json)) as $key => $value) {
            if (!is_string($key)) {
                throw new InvalidArgumentException('Invalid configuration.');
            }
            $data[$key] = $value;
        }
        foreach (['promotion', 'output', 'verification', 'semconv'] as $key) {
            if (isset($data[$key]) && $data[$key] instanceof stdClass) {
                $data[$key] = get_object_vars($data[$key]);
            }
            if (($data[$key] ?? null) === []) {
                unset($data[$key]);
            }
        }
        if (isset($data['paths'])) {
            $data['paths'] = $this->pathList($data['paths'], dirname($path), true);
        }
        if (isset($data['exclude'])) {
            $data['exclude'] = $this->pathList($data['exclude'], dirname($path), false, true);
        }
        if (isset($data['semconv']) && is_array($data['semconv']) && isset($data['semconv']['path'])) {
            $data['semconv']['path'] = $this->pathList([$data['semconv']['path']], dirname($path), true)[0];
        }

        return $data;
    }

    /** @return list<string> */
    private function pathList(mixed $value, string $base, bool $absolute, bool $exclusion = false): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 1000) {
            throw new InvalidArgumentException('Invalid configuration.');
        }
        $result = [];
        foreach ($value as $path) {
            if (!is_string($path) || $path === '' || strlen($path) > 4096 || preg_match('//u', $path) !== 1
                || preg_match('/[\x00-\x1f\x7f]/', $path) !== 0 || strpbrk($path, '\\:') !== false
                || ($exclusion && strpbrk($path, '[]') !== false)) {
                throw new InvalidArgumentException('Invalid configuration.');
            }
            $path = $absolute && !str_starts_with($path, '/') ? $base . '/' . $path : $path;
            $rooted = str_starts_with($path, '/');
            $components = [];
            foreach (explode('/', $path) as $component) {
                if ($component === '..') {
                    throw new InvalidArgumentException('Invalid configuration.');
                }
                if ($component !== '' && $component !== '.') {
                    $components[] = $component;
                }
            }
            $normalized = ($rooted ? '/' : '') . implode('/', $components);
            if (strlen($normalized) > 4096) {
                throw new InvalidArgumentException('Invalid configuration.');
            }
            $result[] = $normalized === '' ? '.' : $normalized;
        }

        return $result;
    }
}
