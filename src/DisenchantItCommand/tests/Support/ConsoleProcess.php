<?php

declare(strict_types=1);

namespace Tests\Support;

use Symfony\Component\Process\Process;

final class ConsoleProcess
{
    private const int TIMEOUT_SECONDS = 60;

    /** @return array{int, string, string} */
    public static function run(string $root, string ...$arguments): array
    {
        return self::runProcess(
            [PHP_BINARY, __DIR__ . '/../../bin/disenchant', ...$arguments],
            $root,
            self::isolatedEnvironment(),
            self::TIMEOUT_SECONDS,
        );
    }

    /**
     * Shared Process execution wrapper used by test helpers that launch
     * `bin/disenchant` or arbitrary commands with explicit cwd and environment.
     *
     * @param array<string> $command
     * @param array<string, bool|string> $environment
     * @return array{int, string, string}
     */
    public static function runProcess(array $command, ?string $cwd, array $environment, float $timeout): array
    {
        $process = new Process(
            $command,
            $cwd,
            [...self::isolatedEnvironment(), ...$environment],
        );
        $process->setTimeout($timeout);
        $process->run();

        return [
            $process->getExitCode() ?? 1,
            $process->getOutput(),
            $process->getErrorOutput(),
        ];
    }

    /**
     * Symfony Process merges supplied variables with the inherited environment, so
     * an empty array would not reproduce the previous isolated proc_open launch.
     * Mask the DisenchantIt variables that a parent process may have injected,
     * then apply no further overrides.
     *
     * @return array<string, bool|string>
     */
    private static function isolatedEnvironment(): array
    {
        return [
            'DISENCHANT_MIN_OCCURRENCES' => false,
            'DISENCHANT_VERIFY_SYNTAX' => false,
        ];
    }
}
