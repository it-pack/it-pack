<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Console;

use Closure;
use ItPack\CommandIt\Contract\Application\CommandRegistryInterface;
use ItPack\CommandIt\Contract\Command\CommandBusInterface;
use ItPack\CommandIt\Contract\Command\CommandDefinitionInterface;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Contract\ApplicationInterface;
use Symfony\Component\Console\Application as SymfonyApplication;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleException;
use Symfony\Component\Console\Exception\RuntimeException as ConsoleRuntimeException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class Application extends SymfonyApplication implements ApplicationInterface
{
    /** @param Closure(CommandDefinitionInterface, CommandBusInterface): ProjectedCommand $projectCommand */
    public function __construct(
        CommandRegistryInterface $registry,
        CommandBusInterface $bus,
        string $version,
        Closure $projectCommand,
    ) {
        parent::__construct('DisenchantIt', $version);
        $this->setAutoExit(false);
        $this->setCatchExceptions(false);
        foreach ($registry->definitions() as $definition) {
            $this->addCommand($projectCommand($definition, $bus));
        }
    }

    public function doRun(InputInterface $input, OutputInterface $output): int
    {
        $input->setInteractive(false);
        try {
            $this->validateInput($input);

            return parent::doRun($input, $output);
        } catch (Throwable $throwable) {
            return $this->reportFailure($output, $throwable);
        }
    }

    private function validateInput(InputInterface $input): void
    {
        if ($input instanceof ArgvInput) {
            $this->validateOccurrences($input->getRawTokens());
        }
    }

    private function reportFailure(OutputInterface $output, Throwable $throwable): int
    {
        try {
            $this->writeError($output, $throwable);
        } catch (Throwable) {
            return 3;
        }

        return $throwable instanceof ConsoleException ? 2 : 3;
    }

    private function writeError(OutputInterface $output, Throwable $throwable): void
    {
        if ($output instanceof ConsoleOutputInterface) {
            $output->getErrorOutput()->writeln(
                $this->diagnosticCode($throwable)->message(),
                OutputInterface::OUTPUT_RAW,
            );
        }
    }

    private function diagnosticCode(Throwable $throwable): DiagnosticCode
    {
        return $throwable instanceof ConsoleException
            ? DiagnosticCode::UsageInvalid
            : DiagnosticCode::Internal;
    }

    /** @param list<string> $tokens */
    private function validateOccurrences(array $tokens): void
    {
        $seen = [];
        foreach ($tokens as $token) {
            if ($token === '--') {
                break;
            }
            if (!str_starts_with($token, '--')) {
                continue;
            }
            $this->validateToken($token, $seen);
        }
    }

    /** @param array<string, bool> $seen */
    private function validateToken(string $token, array &$seen): void
    {
        $parts = explode('=', substr($token, 2), 2);
        $name = $parts[0];
        $negated = str_starts_with($name, 'no-') && $this->isBoolOption(substr($name, 3));
        if ($negated) {
            $name = substr($name, 3);
        }
        $type = $this->getOptionType($name);
        if ($type === null) {
            return;
        }
        if ($type === 'bool') {
            $this->validateBoolOption($name, $negated, $seen);

            return;
        }
        $this->validateValueOption($name, $type, $seen);
    }

    /** @param array<string, bool> $seen */
    private function validateBoolOption(string $name, bool $negated, array &$seen): void
    {
        if (isset($seen[$name]) && $seen[$name] !== $negated) {
            throw new ConsoleRuntimeException('Conflicting options.');
        }
        $seen[$name] = $negated;
    }

    /** @param array<string, bool> $seen */
    private function validateValueOption(string $name, string $type, array &$seen): void
    {
        if ($type !== 'string[]' && isset($seen[$name])) {
            throw new ConsoleRuntimeException('Repeated option.');
        }
        $seen[$name] = true;
    }

    private function getOptionType(string $name): ?string
    {
        foreach ($this->all() as $command) {
            $definition = $command->getDefinition();
            if ($definition->hasOption($name)) {
                $option = $definition->getOption($name);
                if ($option->isArray()) {
                    return 'string[]';
                }
                return $option->acceptValue() ? 'string' : 'bool';
            }
        }
        return null;
    }

    private function isBoolOption(string $name): bool
    {
        foreach ($this->all() as $command) {
            $definition = $command->getDefinition();
            if ($definition->hasOption($name)) {
                return !$definition->getOption($name)->acceptValue();
            }
        }
        return false;
    }
}
