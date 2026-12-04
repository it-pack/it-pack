<?php

declare(strict_types=1);

namespace ItPack\ConfigureIt\Adapter;

use ItPack\ConfigureIt\Contract\ConfigurationReaderInterface;
use ItPack\ConfigureIt\Contract\ValueObject\ConfigurationResourceInterface;
use ItPack\ConfigureIt\Exception\ReadException;
use ItPack\ConfigureIt\ValueObject\Format;

/**
 * Reads environment variables into the lossless EnvLoader transport.
 *
 * Knows how to read ENV; never parses format. Implements the
 * `ConfigurationReader` port.
 *
 * @see docs/architecture/MODEL.md "Configuration Reader"
 */
final readonly class EnvReader implements ConfigurationReaderInterface
{
    /**
     * @param list<string>|null $only when set, only these variable names are read.
     */
    public function __construct(
        private ?array $only = null,
    ) {
    }

    public function read(ConfigurationResourceInterface $resource): string
    {
        if (!$this->supports($resource)) {
            throw new ReadException(sprintf('EnvReader cannot read format "%s".', $resource->format()->value));
        }

        $process = null === $this->only ? getenv() : [];
        $server = null === $this->only
            ? array_filter($_SERVER, static fn (mixed $v): bool => is_string($v))
            : $_SERVER;
        $names = $this->only ?? array_unique(array_merge(array_keys($_ENV), array_keys($server), array_keys($process)));
        $lines = [];

        foreach ($names as $key) {
            $key = (string) $key;
            if (array_key_exists($key, $_ENV)) {
                $value = $_ENV[$key];
            } elseif (array_key_exists($key, $server)) {
                $value = $server[$key];
            } else {
                $value = null === $this->only ? ($process[$key] ?? false) : getenv($key);
                if (false === $value) {
                    continue;
                }
            }

            if (!is_string($value)) {
                throw new ReadException('Environment variable has a non-string value.');
            }

            $lines[] = base64_encode($key) . ':' . base64_encode($value);
        }

        return EnvLoader::TRANSPORT_PREFIX . implode("\n", $lines);
    }

    public function supports(ConfigurationResourceInterface $resource): bool
    {
        return Format::ENV === $resource->format()
            && str_starts_with($resource->uri(), 'env://');
    }
}
