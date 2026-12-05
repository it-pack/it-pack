<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Console;

use InvalidArgumentException;
use ItPack\CommandIt\Contract\Command\ArgumentInterface;
use ItPack\CommandIt\Contract\Command\CommandBusInterface;
use ItPack\CommandIt\Contract\Command\CommandDefinitionInterface;
use ItPack\CommandIt\Contract\Command\OptionInterface;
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
            $this->addArgument(
                $argument->name()->toString(),
                $this->argumentMode($argument),
                $argument->description(),
            );
        }
        foreach ($this->definition->options() as $option) {
            $this->addOption(
                $option->name()->toString(),
                null,
                $this->optionMode($option),
                $option->description(),
            );
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $format = $this->optionValue($input->getOptions(), 'format');
            if ($format !== null && !$this->isValidFormat($format)) {
                return $this->reportUsage($output);
            }
            $request = $this->buildRequest($input, $format);
            $result = $this->dispatch($request);
            $json = $this->render($result);
            if (strlen($json) > $this->reportLimit($result)) {
                $this->writeReportLimit($output);

                return 3;
            }
            $this->writeDiagnostics($output, $result);
            $this->write($output, $json);

            return $this->exitCode($result, $request);
        } catch (Throwable) {
            return $this->reportInternal($output);
        }
    }

    /** @return int<0, 7> */
    private function argumentMode(ArgumentInterface $argument): int
    {
        $mode = $argument->required() ? InputArgument::REQUIRED : InputArgument::OPTIONAL;
        if ($argument->name()->toString() === 'paths') {
            $mode |= InputArgument::IS_ARRAY;
        }

        return $mode;
    }

    /** @return int<0, 127> */
    private function optionMode(OptionInterface $option): int
    {
        $mode = $option->type() === 'bool' ? InputOption::VALUE_NEGATABLE : InputOption::VALUE_REQUIRED;
        if ($option->type() === 'string[]') {
            $mode |= InputOption::VALUE_IS_ARRAY;
        }

        return $mode;
    }

    /** @param array<mixed> $options */
    private function optionValue(array $options, string $key): mixed
    {
        return $options[$key] ?? null;
    }

    private function isValidFormat(mixed $format): bool
    {
        return is_string($format) && OutputFormat::isValid($format);
    }

    private function reportUsage(OutputInterface $output): int
    {
        $this->write($this->errorOutput($output), DiagnosticCode::UsageInvalid->message());

        return 2;
    }

    private function buildRequest(InputInterface $input, mixed $format): Request
    {
        $name = CommandName::from($this->definition->name()->toString());
        $arguments = $input->getArguments();
        $options = $input->getOptions();

        return new Request(
            $name,
            $this->stringList($this->optionValue($arguments, 'paths')),
            $this->stringOrNull($this->optionValue($options, 'config')),
            $this->boolOrNull($this->optionValue($options, 'dry-run')),
            $this->stringList($this->optionValue($options, 'exclude')),
            $this->stringOrNull($format),
            $this->stringOrNull($this->optionValue($arguments, 'dir')),
        );
    }

    /** @return list<string>|null */
    private function stringList(mixed $value): ?array
    {
        if ($value === null || $value === []) {
            return null;
        }

        return $this->toStringList($value);
    }

    /** @return list<string> */
    private function toStringList(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException('Invalid input.');
        }
        $result = [];
        foreach ($value as $item) {
            $result[] = $this->toString($item);
        }

        return $result;
    }

    private function toString(mixed $value): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid input.');
        }

        return $value;
    }

    private function stringOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return $this->toString($value);
    }

    private function boolOrNull(mixed $value): ?bool
    {
        if ($value === null) {
            return null;
        }
        if (!is_bool($value)) {
            throw new InvalidArgumentException('Invalid input.');
        }

        return $value;
    }

    private function dispatch(Request $request): ResultInterface
    {
        $result = $this
            ->bus
            ->dispatch(
                new Command(
                    $this->definition->name(),
                    new CommandInput(),
                    $request,
                ),
            )->payload();
        if (!$result instanceof ResultInterface
            || $result->command !== $request->command
            || !OutputFormat::isValid($result->outputFormat)) {
            throw new UnexpectedValueException('Invalid command result.');
        }

        return $result;
    }

    private function render(ResultInterface $result): string
    {
        $payload = $result->jsonSerialize();
        unset($payload['diagnostics']);

        return $result->outputFormat === 'text'
            ? $this->formatText($result)
            : $this->serializePayload($payload);
    }

    private function reportLimit(ResultInterface $result): int
    {
        $limit = $result instanceof ConsoleReportLimitInterface
            ? $result->consoleReportMaxBytes
            : ConsoleReportLimitInterface::DEFAULT_BYTES;
        if ($limit < 1 || $limit > ConsoleReportLimitInterface::MAX_BYTES) {
            throw new UnexpectedValueException('Invalid console report limit.');
        }

        return $limit;
    }

    private function writeDiagnostics(OutputInterface $output, ResultInterface $result): void
    {
        foreach ($result->diagnostics as $diagnostic) {
            if (!$diagnostic instanceof DiagnosticInterface) {
                throw new UnexpectedValueException('Invalid diagnostic.');
            }
            $this->write($this->errorOutput($output), $diagnostic->code->message());
        }
    }

    private function exitCode(ResultInterface $result, Request $request): int
    {
        return match ($result->status) {
            Status::Success => $this->successExit($result, $request),
            Status::Invalid => 2,
            Status::Failed => 3,
            Status::Interrupted => 130,
        };
    }

    private function successExit(ResultInterface $result, Request $request): int
    {
        if ($result->changes === [] || !$this->reportsChanges($result->command, $request->dryRun)) {
            return 0;
        }

        return 1;
    }

    private function reportsChanges(CommandName $command, ?bool $dryRun): bool
    {
        return $command === CommandName::Check
            || ($command === CommandName::Fix && $dryRun === true);
    }

    private function reportInternal(OutputInterface $output): int
    {
        try {
            $this->write($this->errorOutput($output), DiagnosticCode::Internal->message());
        } catch (Throwable) {
            // Reporting itself may fail, including when the pipe is closed, and
            // no independent reporting path remains at this last-resort sink.
            // @runit-allow-empty-catch
        }

        return 3;
    }

    private function formatText(ResultInterface $result): string
    {
        $lines = [$result->command->value . ': ' . $result->status->value];
        $this->appendConfiguration($lines, $result);
        $this->appendCommandDetails($lines, $result);

        return implode("\n", $lines);
    }

    /** @param list<string> $lines */
    private function appendConfiguration(array &$lines, ResultInterface $result): void
    {
        if ($result->configuration instanceof ConfigurationExplanationInterface) {
            foreach ($result->configuration->jsonSerialize() as $field => $entry) {
                $lines[] = $this->configurationLine($field, $entry);
            }
        }
    }

    /** @param array{value: mixed, origin: string} $entry */
    private function configurationLine(string $field, array $entry): string
    {
        $value = json_encode($entry['value'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return $field . ': ' . $value . ' (' . $entry['origin'] . ')';
    }

    /** @param list<string> $lines */
    private function appendCommandDetails(array &$lines, ResultInterface $result): void
    {
        if ($result->command === CommandName::Detect) {
            $this->appendDetect($lines, $result);
        }
        if ($result->command === CommandName::Check || $result->command === CommandName::Fix) {
            $this->appendCheckFix($lines, $result);
        }
    }

    /** @param list<string> $lines */
    private function appendDetect(array &$lines, ResultInterface $result): void
    {
        $this->appendCounts($lines, $result);
        foreach ($result->findings as $finding) {
            $lines[] = json_encode($finding, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }
    }

    /** @param list<string> $lines */
    private function appendCounts(array &$lines, ResultInterface $result): void
    {
        foreach ($result->counts as $name => $count) {
            $lines[] = $name . ': ' . $count;
        }
    }

    /** @param list<string> $lines */
    private function appendCheckFix(array &$lines, ResultInterface $result): void
    {
        $this->appendCounts($lines, $result);
        $this->appendApplication($lines, $result);
        foreach ($result->changes as $change) {
            $lines[] = json_encode($change, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }
        $this->appendApplied($lines, $result);
    }

    /** @param list<string> $lines */
    private function appendApplication(array &$lines, ResultInterface $result): void
    {
        if ($result->application !== ApplicationStatus::NotAttempted) {
            $lines[] = 'application: ' . $result->application->value;
        }
    }

    /** @param list<string> $lines */
    private function appendApplied(array &$lines, ResultInterface $result): void
    {
        if ($result instanceof AppliedPathsInterface) {
            foreach ($result->appliedPaths as $appliedPath) {
                $lines[] = 'applied: ' . json_encode($appliedPath, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            }
        }
    }

    /** @param array<string, mixed> $payload
     * @throws JsonException
     */
    private function serializePayload(array $payload): string
    {
        $parts = [];
        foreach ($payload as $key => $value) {
            $parts[] = $this->serializeEntry($key, $value);
        }

        return '{' . implode(',', $parts) . '}';
    }

    private function serializeEntry(string $key, mixed $value): string
    {
        if ($key === 'findings' || $key === 'changes') {
            return $this->serializeArrayEntry($key, $value);
        }

        return json_encode($key, JSON_THROW_ON_ERROR) . ':' . json_encode($value, JSON_THROW_ON_ERROR);
    }

    private function serializeArrayEntry(string $key, mixed $value): string
    {
        if (!is_array($value)) {
            throw new UnexpectedValueException('Invalid result structure.');
        }
        $entries = [];
        foreach ($value as $entry) {
            $entries[] = json_encode($entry, JSON_THROW_ON_ERROR);
        }

        return json_encode($key, JSON_THROW_ON_ERROR) . ':[' . implode(',', $entries) . ']';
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

        $this->writeStream($output->getStream(), $message . "\n");
    }

    /** @param resource $stream */
    private function writeStream(mixed $stream, string $message): void
    {
        $length = strlen($message);
        $offset = 0;
        while ($offset < $length) {
            $offset += $this->writeChunk($stream, $message, $offset, $length);
        }
        if (!@fflush($stream)) {
            throw new RuntimeException('Output failed.');
        }
    }

    /** @param resource $stream */
    private function writeChunk(mixed $stream, string $message, int $offset, int $length): int
    {
        $written = @fwrite($stream, substr($message, $offset), max(0, $length - $offset));
        if ($written === false || $written === 0) {
            throw new RuntimeException('Output failed.');
        }

        return $written;
    }
}
