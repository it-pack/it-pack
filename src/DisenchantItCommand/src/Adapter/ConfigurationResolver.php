<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use Closure;
use InvalidArgumentException;
use ItPack\ConfigureIt\Adapter\EnvSource;
use ItPack\ConfigureIt\Contract\ConfigurationDocumentFactoryInterface;
use ItPack\ConfigureIt\Contract\ConfigurationGraphInterface;
use ItPack\ConfigureIt\Contract\ConfigurationNodeInterface;
use ItPack\ConfigureIt\Contract\ConfigurationPipelineInterface;
use ItPack\ConfigureIt\Contract\ConfigurationSchemaInterface;
use ItPack\ConfigureIt\Core\ConfigurationBuilder;
use ItPack\ConfigureIt\Core\ConfigurationLayer;
use ItPack\ConfigureIt\Exception\ReadException;
use ItPack\ConfigureIt\Wiring\DefaultConfigurationWiring;
use ItPack\DisenchantItCommand\Contract\ConfigurationJsonDecoderInterface;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use ItPack\DisenchantItCommand\ValueObject\ConfigurationDefaults;
use ItPack\DisenchantItCommand\ValueObject\ConfigurationLimits;
use RuntimeException;

/** Safe boundary around ConfigureIt's merge pipeline with graph validation. */
final readonly class ConfigurationResolver implements ConfigurationResolverInterface
{
    public function __construct(
        private ConfigurationJsonDecoderInterface $decoder,
        private ConfigurationDocumentFactoryInterface $factory,
        private ConfigurationPipelineInterface $pipeline,
        private ?ConfigurationSchemaInterface $schema = null,
        private string|ReadException|null $environmentSnapshot = null,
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
        $defaults = ConfigurationDefaults::init();
        $defaults['paths'] = $this->pathList($defaults['paths'], $directory, true);

        $layers = [
            'default' => $defaults,
            'cli' => fn (): array => $this->cliLayer($paths, $excludes, $directory),
        ];
        $graph = $this->buildGraph($layers, $directory, $file, $environment);
        if (!$graph instanceof ConfigurationGraphInterface) {
            throw new RuntimeException('Unable to resolve configuration.');
        }

        $origins = array_map(fn (ConfigurationNodeInterface $node): string => $node->source(), $graph->nodes());

        $values = $graph->toArray();
        $this->decodeDictionaryKeys($values);

        return ['values' => $values, 'origins' => $origins];
    }

    /** @param array<string, mixed> $values */
    private function decodeDictionaryKeys(array &$values): void
    {
        if (!array_key_exists('dictionary', $values)) {
            return;
        }
        if (!is_array($values['dictionary'])) {
            throw new InvalidArgumentException('Invalid configuration.');
        }
        $decoded = [];
        foreach ($values['dictionary'] as $key => $value) {
            $decoded[$this->decodeDictionaryKey($key)] = $value;
        }
        $values['dictionary'] = $decoded;
    }

    private function decodeDictionaryKey(int|string $key): string
    {
        if (!is_string($key) || !str_starts_with($key, 'd_')) {
            throw new InvalidArgumentException('Invalid configuration.');
        }
        $literal = @hex2bin(substr($key, 2));
        if ($literal === false || strlen($literal) > 4096) {
            throw new InvalidArgumentException('Invalid configuration.');
        }
        return $literal;
    }

    /**
     * @param array<string, mixed> $environment
     * @return array<string, mixed>
     */
    private function environmentLayer(array $environment): array
    {
        $env = [];
        foreach ($environment as $key => $value) {
            $this->applyEnvironmentEntry($env, $key, $value);
        }

        return $env;
    }

    /** @param array<string, mixed> $env */
    private function applyEnvironmentEntry(array &$env, string $key, mixed $value): void
    {
        match ($key) {
            'DISENCHANT_MIN_OCCURRENCES' => $env['minOccurrences'] = $this->parseOccurrences($value),
            'DISENCHANT_VERIFY_SYNTAX' => $env['verification'] = ['syntax' => $this->parseBool($value)],
            default => throw new InvalidArgumentException('Invalid configuration.'),
        };
    }

    private function parseOccurrences(mixed $value): int
    {
        if (!is_string($value) || preg_match('/^[1-9][0-9]{0,5}$/D', $value) !== 1) {
            throw new InvalidArgumentException('Invalid configuration.');
        }

        return (int) $value;
    }

    private function parseBool(mixed $value): bool
    {
        if ($value !== 'true' && $value !== 'false') {
            throw new InvalidArgumentException('Invalid configuration.');
        }

        return $value === 'true';
    }

    /**
     * @param list<string>|null $paths
     * @param list<string>|null $excludes
     * @return array<string, mixed>
     */
    private function cliLayer(?array $paths, ?array $excludes, string $directory): array
    {
        $cli = [];
        if ($paths !== null) {
            $cli['paths'] = $this->pathList($paths, $directory, true);
        }
        if ($excludes !== null) {
            $cli['exclude'] = $this->pathList($excludes, $directory, false, true);
        }

        return $cli;
    }

    /**
     * @param array<string, array<string, mixed>|Closure(): array<string, mixed>> $layers
     * @param array<string, string> $environment
     */
    private function buildGraph(
        array $layers,
        string $directory,
        ?string $file,
        array $environment,
    ): ?ConfigurationGraphInterface {
        $graph = null;
        $pipeline = new CapturingConfigurationPipeline(
            $this->pipeline,
            $this->factory,
            static function (ConfigurationGraphInterface $resolved) use (&$graph): void {
                $graph = $resolved;
            },
        );
        $builder = new ConfigurationBuilder(
            new CommandConfigurationFactory(new CommandDocumentFactory(), $pipeline),
            new DefaultConfigurationWiring(),
        );
        $data = new ConfigurationLayerData($layers);
        $selected = new ConfigurationFileSource($directory, $file);
        $filePath = $file ?? 'disenchant.json';
        $filePath = str_starts_with($filePath, '/') ? $filePath : $directory . '/' . $filePath;

        $base = dirname($filePath);
        $env = new ConfigurationEnvironment($this->environmentSnapshot ?? $environment, $this->environmentLayer(...));
        $builder->addReader($data)->addReader(new ConfigurationFileReader($filePath))
            ->addReader($env)->addLoader($data)
            ->addLoader(new ConfigurationFileLoader($this->decoder, $base, $this->pathList(...)))->addLoader($env);
        if ($this->schema instanceof ConfigurationSchemaInterface) {
            $builder->withSchema(new SafeConfigurationSchema($this->schema));
        }
        $this->addLayers($builder, $layers, $selected);
        $builder->build()->resolve();

        return $graph;
    }

    /** @param array<string, array<string, mixed>|Closure(): array<string, mixed>> $layers */
    private function addLayers(ConfigurationBuilder $builder, array $layers, ConfigurationFileSource $selected): void
    {
        foreach (['default' => 0, 'file' => 1, 'environment' => 2, 'cli' => 3] as $name => $precedence) {
            $builder->addLayer(new ConfigurationLayer(
                [match ($name) {
                    'file' => $selected,
                    'environment' => new EnvSource(),
                    default => new ConfigurationLayerData([$name => $layers[$name]]),
                }],
                $precedence,
                id: $name,
            ));
        }
    }

    /** @return list<string> */
    private function pathList(mixed $value, string $base, bool $absolute, bool $exclusion = false): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > ConfigurationLimits::LIST_MAX_ITEMS) {
            throw new InvalidArgumentException('Invalid configuration.');
        }
        $result = [];
        foreach ($value as $path) {
            $result[] = $this->normalizePath($path, $base, $absolute, $exclusion);
        }

        return $result;
    }

    private function normalizePath(mixed $path, string $base, bool $absolute, bool $exclusion): string
    {
        $path = $this->assertValidPath($path, $exclusion);
        $path = $this->applyBase($path, $base, $absolute);

        $rooted = str_starts_with($path, '/');
        $normalized = ($rooted ? '/' : '') . implode('/', $this->pathComponents($path));
        $this->assertNormalizedLength($normalized);

        return $normalized === '' ? '.' : $normalized;
    }

    private function applyBase(string $path, string $base, bool $absolute): string
    {
        if ($absolute && !str_starts_with($path, '/')) {
            return $base . '/' . $path;
        }

        return $path;
    }

    private function assertValidPath(mixed $path, bool $exclusion): string
    {
        $path = $this->assertPathType($path);
        $this->assertPathLength($path);
        $this->assertPathChars($path);
        $this->assertNotExcluded($path, $exclusion);

        return $path;
    }

    private function assertPathType(mixed $path): string
    {
        if (!is_string($path) || $path === '') {
            throw new InvalidArgumentException('Invalid configuration.');
        }

        return $path;
    }

    private function assertPathLength(string $path): void
    {
        if (strlen($path) > ConfigurationLimits::PATH_MAX_BYTES || preg_match('//u', $path) !== 1) {
            throw new InvalidArgumentException('Invalid configuration.');
        }
    }

    private function assertPathChars(string $path): void
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $path) !== 0 || strpbrk($path, '\\:') !== false) {
            throw new InvalidArgumentException('Invalid configuration.');
        }
    }

    private function assertNotExcluded(string $path, bool $exclusion): void
    {
        if ($exclusion && strpbrk($path, '[]') !== false) {
            throw new InvalidArgumentException('Invalid configuration.');
        }
    }

    /** @return list<string> */
    private function pathComponents(string $path): array
    {
        $components = [];
        foreach (explode('/', $path) as $component) {
            if ($component === '..') {
                throw new InvalidArgumentException('Invalid configuration.');
            }
            if ($component !== '' && $component !== '.') {
                $components[] = $component;
            }
        }

        return $components;
    }

    private function assertNormalizedLength(string $normalized): void
    {
        if (strlen($normalized) > ConfigurationLimits::PATH_MAX_BYTES) {
            throw new InvalidArgumentException('Invalid configuration.');
        }
    }

}
