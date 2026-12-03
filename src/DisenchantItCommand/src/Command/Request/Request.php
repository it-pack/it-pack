<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Request;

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
        $this->validateLists($paths, $excludes);
        $this->validatePaths($command, $paths, $excludes);
        $this->validateDryRun($command, $dryRun);
        $this->validateFormat($command, $format);
        $this->validateConfiguration($command, $config, $directory);
    }

    /**
     * @param ?array<mixed> $paths
     * @param ?array<mixed> $excludes
     */
    private function validateLists(?array $paths, ?array $excludes): void
    {
        if ($paths !== null && !$this->isStringList($paths)) {
            throw new InvalidArgumentException('Paths must be a list of strings.');
        }
        if ($excludes !== null && !$this->isStringList($excludes)) {
            throw new InvalidArgumentException('Excludes must be a list of strings.');
        }
    }

    /** @param array<mixed> $values */
    private function isStringList(array $values): bool
    {
        return array_is_list($values) && !array_any($values, static fn (mixed $value): bool => !is_string($value));
    }

    /**
     * @param ?array<mixed> $paths
     * @param ?array<mixed> $excludes
     */
    private function validatePaths(CommandName $command, ?array $paths, ?array $excludes): void
    {
        if (!$command->supportsPaths() && $paths !== null) {
            throw new InvalidArgumentException('Configuration commands do not accept paths.');
        }
        if (!$command->supportsPaths() && $excludes !== null) {
            throw new InvalidArgumentException('Configuration commands do not accept excludes.');
        }
    }

    private function validateDryRun(CommandName $command, ?bool $dryRun): void
    {
        if (!$command->supportsDryRun() && $dryRun !== null) {
            throw new InvalidArgumentException('Dry run is only supported by fix.');
        }
    }

    private function validateFormat(CommandName $command, ?string $format): void
    {
        if ($format !== null && (!$command->supportsFormat() || !OutputFormat::isValid($format))) {
            throw new InvalidArgumentException('Invalid output format.');
        }
    }

    private function validateConfiguration(CommandName $command, ?string $config, ?string $directory): void
    {
        if ($directory !== null && !$command->supportsDirectory()) {
            throw new InvalidArgumentException('Directory is only supported by init.');
        }
        if (!$command->supportsConfig() && $config !== null) {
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
