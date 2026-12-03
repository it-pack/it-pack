<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use Closure;
use InvalidArgumentException;
use ItPack\ConfigureIt\Contract\ConfigurationDocumentInterface;
use ItPack\ConfigureIt\Contract\ConfigurationLoaderInterface;
use ItPack\ConfigureIt\Contract\ConfigurationReaderInterface;
use ItPack\ConfigureIt\Contract\ConfigurationSourceInterface;
use ItPack\ConfigureIt\Contract\ValueObject\ConfigurationResourceInterface;
use ItPack\ConfigureIt\Core\ConfigurationDocument;
use ItPack\ConfigureIt\ValueObject\ConfigurationResource;
use ItPack\ConfigureIt\ValueObject\Format;
use ItPack\DisenchantItCommand\Contract\ConfigurationJsonDecoderInterface;
use ItPack\DisenchantItCommand\ValueObject\ConfigurationLimits;
use RuntimeException;
use stdClass;

final class SelectedConfigurationFile implements
    ConfigurationSourceInterface,
    ConfigurationReaderInterface,
    ConfigurationLoaderInterface
{
    private bool $missing = false;

    /** @param Closure(mixed, string, bool, bool): list<string> $normalize */
    public function __construct(
        private readonly string $directory,
        private readonly ?string $file,
        private readonly ConfigurationJsonDecoderInterface $decoder,
        private readonly Closure $normalize,
    ) {
    }

    public function discover(): iterable
    {
        yield new ConfigurationResource('file', Format::JSON);
    }

    /** @noinspection PhpParameterNameChangedDuringInheritanceInspection */
    public function supports(ConfigurationResourceInterface|Format $resource): bool
    {
        return $resource instanceof Format ? $resource === Format::JSON : $resource->uri() === 'file';
    }

    public function read(ConfigurationResourceInterface $resource): string
    {
        $this->missing = false;
        $this->assertReadableDirectory();
        $path = $this->path();
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            return $this->handleMissingStat();
        }
        $this->assertRegularFile($stat, $path);
        $handle = $this->open($path);

        return $this->readHandle($handle, $stat);
    }

    private function assertReadableDirectory(): void
    {
        if (!is_dir($this->directory) || !is_readable($this->directory)) {
            throw new RuntimeException('Unable to read configuration.');
        }
    }

    private function handleMissingStat(): string
    {
        if ($this->file === null) {
            $this->missing = true;

            return '';
        }

        throw new RuntimeException('Unable to read configuration.');
    }

    /** @param array<int|string, int> $stat */
    private function assertRegularFile(array $stat, string $path): void
    {
        if (($stat['mode'] & 0o170000) !== 0o100000 || !is_readable($path)) {
            throw new RuntimeException('Unable to read configuration.');
        }
    }

    /** @return resource */
    private function open(string $path): mixed
    {
        $handle = @fopen($path, 'rnb');
        if ($handle === false) {
            throw new RuntimeException('Unable to read configuration.');
        }

        return $handle;
    }

    /**
     * @param resource $handle
     * @param array<int|string, int> $stat
     */
    private function readHandle(mixed $handle, array $stat): string
    {
        try {
            $this->assertSameFile($handle, $stat);

            return $this->readContents($handle);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param resource $handle
     * @param array<int|string, int> $stat
     */
    private function assertSameFile(mixed $handle, array $stat): void
    {
        $opened = fstat($handle);
        if ($opened === false || ($opened['mode'] & 0o170000) !== 0o100000
            || $opened['dev'] !== $stat['dev'] || $opened['ino'] !== $stat['ino']) {
            throw new RuntimeException('Unable to read configuration.');
        }
    }

    /** @param resource $handle */
    private function readContents(mixed $handle): string
    {
        $json = stream_get_contents($handle, ConfigurationSize::MAX_BYTES + 1);
        if ($json === false || strlen($json) > ConfigurationSize::MAX_BYTES) {
            throw new RuntimeException('Unable to read configuration.');
        }

        return $json;
    }

    public function name(): string
    {
        return 'selected-json';
    }

    public function load(string $raw): ConfigurationDocumentInterface
    {
        if ($this->missing) {
            return new ConfigurationDocument([], Format::JSON, 'file');
        }

        return new ConfigurationDocument($this->normalizeData($this->decodeData($raw)), Format::JSON, 'file');
    }

    /** @return array<string, mixed> */
    private function decodeData(string $raw): array
    {
        $data = [];
        foreach (get_object_vars($this->decoder->decode($raw)) as $key => $value) {
            if (!is_string($key)) {
                throw new InvalidArgumentException('Invalid configuration.');
            }
            $data[$key] = $value;
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function normalizeData(array $data): array
    {
        $this->flattenObjects($data);
        $this->normalizePaths($data, dirname($this->path()));

        return $data;
    }

    /** @param array<string, mixed> $data */
    private function flattenObjects(array &$data): void
    {
        foreach (['promotion', 'output', 'verification', 'semconv'] as $key) {
            $this->flattenObject($data, $key);
        }
    }

    /** @param array<string, mixed> $data */
    private function flattenObject(array &$data, string $key): void
    {
        if (isset($data[$key]) && $data[$key] instanceof stdClass) {
            $data[$key] = get_object_vars($data[$key]);
        }
        if (($data[$key] ?? null) === []) {
            unset($data[$key]);
        }
    }

    /** @param array<string, mixed> $data */
    private function normalizePaths(array &$data, string $base): void
    {
        if (isset($data['paths'])) {
            $data['paths'] = ($this->normalize)($data['paths'], $base, true, false);
        }
        if (isset($data['exclude'])) {
            $data['exclude'] = ($this->normalize)($data['exclude'], $base, false, true);
        }
        $this->normalizeSemconvPath($data, $base);
    }

    /** @param array<string, mixed> $data */
    private function normalizeSemconvPath(array &$data, string $base): void
    {
        if (isset($data['semconv']) && is_array($data['semconv']) && isset($data['semconv']['path'])) {
            $data['semconv']['path'] = ($this->normalize)([$data['semconv']['path']], $base, true, false)[0];
        }
    }

    private function path(): string
    {
        $path = $this->file ?? 'disenchant.json';
        $this->assertValidFileName($path);

        return str_starts_with($path, '/') ? $path : $this->directory . '/' . $path;
    }

    private function assertValidFileName(string $path): void
    {
        $this->assertFileNameLength($path);
        $this->assertFileNameChars($path);
        $this->assertFileNameExtension($path);
    }

    private function assertFileNameLength(string $path): void
    {
        if ($path === '' || strlen($path) > ConfigurationLimits::PATH_MAX_BYTES
            || preg_match('/[\x00-\x1f\x7f]/', $path) !== 0) {
            throw new RuntimeException('Unable to read configuration.');
        }
    }

    private function assertFileNameChars(string $path): void
    {
        if (str_contains($path, '://')) {
            throw new RuntimeException('Unable to read configuration.');
        }
    }

    private function assertFileNameExtension(string $path): void
    {
        if (!str_ends_with($path, '.json')) {
            throw new RuntimeException('Unable to read configuration.');
        }
    }
}
