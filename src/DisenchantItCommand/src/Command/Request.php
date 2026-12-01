<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

use InvalidArgumentException;
use JsonSerializable;

/** Programmatic input; null lists mean absent, [] means explicitly empty. */
final readonly class Request implements InitRequestInterface, JsonSerializable
{
    /**
     * @param ?list<string> $paths
     * @param ?list<string> $excludes
     */
    public function __construct(
        public CommandName $command,
        public ?array $paths = null,
        public ?string $config = null,
        public ?bool $dryRun = null,
        public ?array $excludes = null,
        public ?string $format = null,
        public ?string $directory = null,
    ) {
        if ($paths !== null
            && (!array_is_list($paths) || array_any($paths, static fn (mixed $path): bool => !is_string($path)))) {
            throw new InvalidArgumentException('Paths must be a list of strings.');
        }
        if ($excludes !== null && (!array_is_list($excludes)
            || array_any($excludes, static fn (mixed $exclude): bool => !is_string($exclude)))) {
            throw new InvalidArgumentException('Excludes must be a list of strings.');
        }
        if (!$command->supportsPaths() && $paths !== null) {
            throw new InvalidArgumentException('Configuration commands do not accept paths.');
        }
        if (!$command->supportsPaths() && $excludes !== null) {
            throw new InvalidArgumentException('Configuration commands do not accept excludes.');
        }
        if (!$command->supportsDryRun() && $dryRun !== null) {
            throw new InvalidArgumentException('Dry run is only supported by fix.');
        }
        if ($format !== null && (!$command->supportsFormat() || !OutputFormat::isValid($format))) {
            throw new InvalidArgumentException('Invalid output format.');
        }
        if ($directory !== null && $command !== CommandName::Init) {
            throw new InvalidArgumentException('Directory is only supported by init.');
        }
        if ($command === CommandName::Init && $config !== null) {
            throw new InvalidArgumentException('Init does not accept a configuration file.');
        }
    }

    /**
     * @return array{command: string, paths: ?list<string>, config: ?string, dryRun: ?bool,
     *     excludes: ?list<string>, format: ?string, directory: ?string}
     */
    public function jsonSerialize(): array
    {
        return [
            'command' => $this->command->value,
            'paths' => $this->paths,
            'config' => $this->config,
            'dryRun' => $this->dryRun,
            'excludes' => $this->excludes,
            'format' => $this->format,
            'directory' => $this->directory,
        ];
    }
}
