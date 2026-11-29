<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

use InvalidArgumentException;
use JsonSerializable;

/** Programmatic input; null lists mean absent, [] means explicitly empty. */
final readonly class Request implements RequestInterface, JsonSerializable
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
    ) {
        if ($paths !== null
            && (!array_is_list($paths) || array_any($paths, static fn (mixed $path): bool => !is_string($path)))) {
            throw new InvalidArgumentException('Paths must be a list of strings.');
        }
        if ($excludes !== null && (!array_is_list($excludes)
            || array_any($excludes, static fn (mixed $exclude): bool => !is_string($exclude)))) {
            throw new InvalidArgumentException('Excludes must be a list of strings.');
        }
        if (($command === CommandName::ConfigValidate || $command === CommandName::ConfigExplain) && $paths !== null) {
            throw new InvalidArgumentException('Configuration commands do not accept paths.');
        }
        if (($command === CommandName::ConfigValidate || $command === CommandName::ConfigExplain)
            && $excludes !== null) {
            throw new InvalidArgumentException('Configuration commands do not accept excludes.');
        }
        if ($command !== CommandName::Fix && $dryRun !== null) {
            throw new InvalidArgumentException('Dry run is only supported by fix.');
        }
        if ($format !== null && (!in_array($command, [CommandName::Detect, CommandName::ConfigValidate, CommandName::ConfigExplain], true)
            || !in_array($format, ['text', 'json'], true))) {
            throw new InvalidArgumentException('Invalid output format.');
        }
    }

    /**
     * @return array{command: string, paths: ?list<string>, config: ?string, dryRun: ?bool,
     *     excludes: ?list<string>, format: ?string}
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
        ];
    }
}
