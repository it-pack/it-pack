<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Console;

use InvalidArgumentException;
use ItPack\CommandIt\Contract\Command\CommandBusInterface;
use ItPack\CommandIt\Contract\Command\CommandDefinitionInterface;
use ItPack\CommandIt\Domain\Command;
use ItPack\CommandIt\Domain\CommandInput;
use ItPack\DisenchantItCommand\Command\Report\ApplicationStatus;
use ItPack\DisenchantItCommand\Command\Report\AppliedPathsInterface;
use ItPack\DisenchantItCommand\Command\Report\ConfigurationExplanationInterface;
use ItPack\DisenchantItCommand\Command\Report\ConsoleReportLimitInterface;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticInterface;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;
use ItPack\DisenchantItCommand\Command\Request\Request;
use JsonException;
use RuntimeException;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Throwable;
use UnexpectedValueException;

/** Projects a registered definition onto the same bus used by programmatic callers. */
final class ProjectedCommand extends SymfonyCommand
{
    public function __construct(
        private readonly CommandDefinitionInterface $definition,
        private readonly CommandBusInterface $bus,
    ) {
        parent::__construct($definition->name()->toString());
    }

    protected function configure(): void
    {
        $this->setDescription($this->definition->description());
        foreach ($this->definition->arguments() as $argument) {
            $mode = $argument->required()
                ? InputArgument::REQUIRED
                : InputArgument::OPTIONAL;
            if ($argument->name()->toString() === 'paths') {
                $mode |= InputArgument::IS_ARRAY;
            }
            $this->addArgument(
                $argument->name()->toString(),
                $mode,
                $argument->description(),
            );
        }
        foreach ($this->definition->options() as $option) {
            $mode = $option->type() === 'bool'
                ? InputOption::VALUE_NEGATABLE
                : InputOption::VALUE_REQUIRED;
            if ($option->type() === 'string[]') {
                $mode |= InputOption::VALUE_IS_ARRAY;
            }
            $this->addOption(
                $option
                    ->name()
                    ->toString(),
                null,
                $mode,
                $option->description(),
            );
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $name = CommandName::from($this->definition->name()->toString());
            $arguments = $input->getArguments();
            $options = $input->getOptions();
            $paths = $arguments['paths'] ?? null;
            $paths = $paths === [] ? null : $paths;
            $config = $options['config'] ?? null;
            $dryRun = $options['dry-run'] ?? null;
            $excludes = $options['exclude'] ?? null;
            $format = $options['format'] ?? null;
            $directory = $arguments['dir'] ?? null;
            if ($format !== null && (!is_string($format) || !OutputFormat::isValid($format))) {
                $this->write($this->errorOutput($output), DiagnosticCode::UsageInvalid->message());

                return 2;
            }
            $excludes = $excludes === [] ? null : $excludes;
            if (
                (
                    $paths !== null
                    && (
                        !is_array($paths)
                        || !array_is_list($paths)
                    )
                )
                || (
                    $excludes !== null
                    && (
                        !is_array($excludes)
                        || !array_is_list($excludes)
                    )
                )
                || (
                    $config !== null && !is_string($config)
                )
                || (
                    $dryRun !== null && !is_bool($dryRun)
                )
                || ($directory !== null && !is_string($directory))
            ) {
                throw new InvalidArgumentException('Invalid input.');
            }
            $validatedPaths = null;
            if ($paths !== null) {
                $validatedPaths = [];
                foreach ($paths as $path) {
                    if (!is_string($path)) {
                        throw new InvalidArgumentException('Invalid input.');
                    }
                    $validatedPaths[] = $path;
                }
            }
            $validatedExcludes = null;
            if ($excludes !== null) {
                $validatedExcludes = [];
                foreach ($excludes as $exclude) {
                    if (!is_string($exclude)) {
                        throw new InvalidArgumentException('Invalid input.');
                    }
                    $validatedExcludes[] = $exclude;
                }
            }
            $request = new Request(
                $name,
                $validatedPaths,
                $config,
                $dryRun,
                $validatedExcludes,
                $format,
                $directory,
            );
            $result = $this
                ->bus
                ->dispatch(
                    new Command(
                        $this->definition->name(),
                        new CommandInput(),
                        $request,
                    ),
                )->payload();
            if (
                !$result instanceof ResultInterface
                || $result->command !== $name
                || !OutputFormat::isValid($result->outputFormat)
            ) {
                throw new UnexpectedValueException('Invalid command result.');
            }

            $payload = $result->jsonSerialize();
            unset($payload['diagnostics']);
            $json = $result->outputFormat === 'text'
                ? $this->formatText($result)
                : $this->serializePayload($payload);
            $limit = $result instanceof ConsoleReportLimitInterface
                ? $result->consoleReportMaxBytes : ConsoleReportLimitInterface::DEFAULT_BYTES;
            if ($limit < 1 || $limit > ConsoleReportLimitInterface::MAX_BYTES) {
                throw new UnexpectedValueException('Invalid console report limit.');
            }
            if (strlen($json) > $limit) {
                $this->writeReportLimit($output);

                return 3;
            }
            foreach ($result->diagnostics as $diagnostic) {
                if (!$diagnostic instanceof DiagnosticInterface) {
                    throw new UnexpectedValueException('Invalid diagnostic.');
                }
                $this->write($this->errorOutput($output), $diagnostic->code->message());
            }
            $this->write($output, $json);

            return match ($result->status) {
                Status::Success => $result->changes !== []
                    && (
                        $name === CommandName::Check
                    || (
                        $name === CommandName::Fix
                        && $request->dryRun === true
                    )
                    )
                    ? 1
                    : 0,
                Status::Invalid => 2,
                Status::Failed => 3,
                Status::Interrupted => 130,
            };
        } catch (Throwable) {
            try {
                $this->write($this->errorOutput($output), DiagnosticCode::Internal->message());
            } catch (Throwable) {
                // Reporting itself may fail, including when the pipe is closed.
            }

            return 3;
        }
    }

    private function formatText(ResultInterface $result): string
    {
        $lines = [$result->command->value . ': ' . $result->status->value];
        if ($result->configuration instanceof ConfigurationExplanationInterface) {
            foreach ($result->configuration->jsonSerialize() as $field => $entry) {
                $value = json_encode($entry['value'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                $lines[] = $field . ': ' . $value . ' (' . $entry['origin'] . ')';
            }
        }
        if ($result->command === CommandName::Detect) {
            foreach ($result->counts as $name => $count) {
                $lines[] = $name . ': ' . $count;
            }
            foreach ($result->findings as $finding) {
                $lines[] = json_encode($finding, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            }
        }
        if ($result->command === CommandName::Check || $result->command === CommandName::Fix) {
            foreach ($result->counts as $name => $count) {
                $lines[] = $name . ': ' . $count;
            }
            if ($result->application !== ApplicationStatus::NotAttempted) {
                $lines[] = 'application: ' . $result->application->value;
            }
            foreach ($result->changes as $change) {
                $lines[] = json_encode($change, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            }
            if ($result instanceof AppliedPathsInterface) {
                foreach ($result->appliedPaths as $appliedPath) {
                    $lines[] = 'applied: ' . json_encode($appliedPath, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                }
            }
        }
        return implode("\n", $lines);
    }

    /** @param array<string, mixed> $payload
     * @throws JsonException
     */
    private function serializePayload(array $payload): string
    {
        $parts = [];
        foreach ($payload as $key => $value) {
            if ($key === 'findings' || $key === 'changes') {
                if (!is_array($value)) {
                    throw new UnexpectedValueException('Invalid result structure.');
                }
                $entries = [];
                foreach ($value as $entry) {
                    $entries[] = json_encode($entry, JSON_THROW_ON_ERROR);
                }
                $parts[] = json_encode($key, JSON_THROW_ON_ERROR) . ':['
                    . implode(',', $entries) . ']';
            } else {
                $parts[] = json_encode($key, JSON_THROW_ON_ERROR) . ':'
                    . json_encode($value, JSON_THROW_ON_ERROR);
            }
        }

        return '{' . implode(',', $parts) . '}';
    }

    private function writeReportLimit(OutputInterface $output): void
    {
        $this->write($this->errorOutput($output), DiagnosticCode::ReportLimit->message());
    }

    private function errorOutput(OutputInterface $output): OutputInterface
    {
        if (!$output instanceof ConsoleOutputInterface) {
            throw new RuntimeException('A separate diagnostic stream is required.');
        }

        return $output->getErrorOutput();
    }

    private function write(OutputInterface $output, string $message): void
    {
        if ($output->getVerbosity() === OutputInterface::VERBOSITY_QUIET) {
            return;
        }

        if (!$output instanceof StreamOutput) {
            $output->writeln($message, OutputInterface::OUTPUT_RAW);

            return;
        }

        $message .= "\n";
        $length = strlen($message);
        $offset = 0;
        $stream = $output->getStream();
        while ($offset < $length) {
            $written = @fwrite($stream, substr($message, $offset), max(0, $length - $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Output failed.');
            }
            $offset += $written;
        }
        if (!@fflush($stream)) {
            throw new RuntimeException('Output failed.');
        }
    }
}
