<?php

declare(strict_types=1);

namespace Tests\Unit\Console;

use Codeception\Attribute\DataProvider;
use ItPack\CommandIt\Contract\Command\CommandBusInterface;
use ItPack\CommandIt\Contract\Command\CommandDefinitionInterface;
use ItPack\CommandIt\Contract\Command\CommandResultInterface;
use ItPack\CommandIt\Domain\Argument;
use ItPack\CommandIt\Domain\Option;
use ItPack\CommandIt\Domain\ValueObject\ArgumentName;
use ItPack\CommandIt\Domain\ValueObject\CommandName as CommandItCommandName;
use ItPack\CommandIt\Domain\ValueObject\OptionName;
use ItPack\DisenchantItCommand\Command\Report\ApplicationStatus;
use ItPack\DisenchantItCommand\Command\Report\Change;
use ItPack\DisenchantItCommand\Command\Report\ConfigurationExplanation;
use ItPack\DisenchantItCommand\Command\Report\ConfigurationExplanationInterface;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticInterface;
use ItPack\DisenchantItCommand\Command\Report\Finding;
use ItPack\DisenchantItCommand\Command\Report\Result;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Console\ProjectedCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use UnexpectedValueException;

#[CoversClass(ProjectedCommand::class)]
final class ProjectedCommandEdgeCasesTest extends TestCase
{
    public function testStreamOutputWritesCompleteMessage(): void
    {
        $stream = fopen('php://temp', 'wb+');
        self::assertIsResource($stream);
        try {
            $command = new ProjectedCommand($this->definition(), $this->bus());
            new ReflectionMethod($command, 'write')->invoke($command, new StreamOutput($stream), 'message');
            rewind($stream);
            self::assertSame("message\n", stream_get_contents($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testStreamOutputFailureThrows(): void
    {
        $stream = fopen(__FILE__, 'rb');
        self::assertIsResource($stream);
        try {
            $command = new ProjectedCommand($this->definition(), $this->bus());
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Output failed.');
            new ReflectionMethod($command, 'write')->invoke($command, new StreamOutput($stream), 'message');
        } finally {
            fclose($stream);
        }
    }

    public function testDefinitionProjectsArgumentsAndOptions(): void
    {
        $definition = $this->createMock(CommandDefinitionInterface::class);
        $definition->method('name')->willReturn(CommandItCommandName::fromString('detect'));
        $definition->method('description')->willReturn('Detect');
        $definition->method('arguments')->willReturn([
            new Argument(ArgumentName::fromString('paths'), required: true, description: 'Sources'),
        ]);
        $definition->method('options')->willReturn([
            new Option(OptionName::fromString('exclude'), type: 'string[]'),
            new Option(OptionName::fromString('dry-run'), type: 'bool'),
            new Option(OptionName::fromString('format')),
        ]);
        $command = new ProjectedCommand($definition, $this->bus());
        self::assertTrue($command->getDefinition()->getArgument('paths')->isArray());
        self::assertTrue($command->getDefinition()->getArgument('paths')->isRequired());
        self::assertTrue($command->getDefinition()->getOption('exclude')->isArray());
        self::assertTrue($command->getDefinition()->getOption('dry-run')->isNegatable());
        self::assertTrue($command->getDefinition()->getOption('format')->isValueRequired());
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function invalidInputProvider(): iterable
    {
        yield 'non-list paths' => [['paths' => ['x' => 'src']], []];
        yield 'non-string path' => [['paths' => [42]], []];
        yield 'non-list excludes' => [[], ['exclude' => ['x' => 'vendor']]];
        yield 'non-string exclude' => [[], ['exclude' => [42]]];
        yield 'non-string config' => [[], ['config' => 42]];
        yield 'non-boolean dry run' => [[], ['dry-run' => 'yes']];
        yield 'non-string directory' => [['dir' => 42], []];
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $options
     */
    #[DataProvider('invalidInputProvider')]
    public function testInvalidInputFailsWithoutDispatch(array $arguments, array $options): void
    {
        $bus = $this->bus();
        $bus->expects($this->never())->method('dispatch');
        $command = new ProjectedCommand($this->definition(), $bus);
        $input = $this->createMock(InputInterface::class);
        $input->method('getArguments')->willReturn($arguments);
        $input->method('getOptions')->willReturn($options);
        $errors = new BufferedOutput();
        $output = $this->createMock(ConsoleOutputInterface::class);
        $output->method('getErrorOutput')->willReturn($errors);
        self::assertSame(3, new ReflectionMethod($command, 'execute')->invoke($command, $input, $output));
        self::assertStringContainsString(DiagnosticCode::Internal->message(), $errors->fetch());
    }

    public function testJsonOutputSerializesFindingsAndChanges(): void
    {
        $bus = $this->bus();
        $bus->method('dispatch')->willReturn($this->payloadResult(new Result(
            CommandName::Detect,
            Status::Success,
            true,
            findings: [new Finding('src/a.php')],
            outputFormat: 'json',
        )));
        $command = new ProjectedCommand($this->definition(), $bus);
        $input = $this->createMock(InputInterface::class);
        $input->method('getArguments')->willReturn(['paths' => ['src']]);
        $input->method('getOptions')->willReturn(['exclude' => ['vendor']]);
        $output = new BufferedOutput();
        self::assertSame(0, new ReflectionMethod($command, 'execute')->invoke($command, $input, $output));
        $payload = json_decode($output->fetch(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertIsArray($payload['findings']);
        self::assertCount(1, $payload['findings']);
        self::assertSame([], $payload['changes']);
        self::assertArrayNotHasKey('diagnostics', $payload);
    }

    public function testFailedResultReturnsFailureExitCode(): void
    {
        $bus = $this->bus();
        $bus->method('dispatch')->willReturn($this->payloadResult(
            new Result(CommandName::Detect, Status::Failed, false),
        ));
        $command = new ProjectedCommand($this->definition(), $bus);
        $output = new BufferedOutput();
        self::assertSame(3, new ReflectionMethod($command, 'execute')->invoke($command, new ArrayInput([]), $output));
        self::assertSame("detect: failed\n", $output->fetch());
    }

    public function testCheckWithChangesReturnsOne(): void
    {
        $bus = $this->bus();
        $bus->method('dispatch')->willReturn($this->payloadResult(new Result(
            CommandName::Check,
            Status::Success,
            true,
            changes: [new Change('src/example.php', 'replace')],
        )));
        $command = new ProjectedCommand($this->definition('check'), $bus);
        self::assertSame(1, new ReflectionMethod($command, 'execute')->invoke(
            $command,
            new ArrayInput([]),
            new BufferedOutput(),
        ));
    }

    public function testDryRunFixWithChangesReturnsOne(): void
    {
        $bus = $this->bus();
        $bus->method('dispatch')->willReturn($this->payloadResult(new Result(
            CommandName::Fix,
            Status::Success,
            true,
            changes: [new Change('src/example.php', 'replace')],
        )));
        $command = new ProjectedCommand($this->definition('fix'), $bus);
        $input = $this->createMock(InputInterface::class);
        $input->method('getArguments')->willReturn([]);
        $input->method('getOptions')->willReturn(['dry-run' => true]);

        self::assertSame(1, new ReflectionMethod($command, 'execute')->invoke($command, $input, new BufferedOutput()));
    }

    public function testMismatchedBusResultReportsInternalFailure(): void
    {
        $bus = $this->bus();
        $bus->method('dispatch')->willReturn($this->payloadResult(new Result(CommandName::Fix, Status::Success, true)));
        $command = new ProjectedCommand($this->definition(), $bus);
        $errors = new BufferedOutput();
        $output = $this->createMock(ConsoleOutputInterface::class);
        $output->method('getErrorOutput')->willReturn($errors);

        self::assertSame(3, new ReflectionMethod($command, 'execute')->invoke($command, new ArrayInput([]), $output));
        self::assertSame(DiagnosticCode::Internal->message() . "\n", $errors->fetch());
    }

    public function testDiagnosticSinkFailureStillReturnsInternalFailure(): void
    {
        $bus = $this->bus();
        $bus->method('dispatch')->willThrowException(new RuntimeException('dispatch failed'));
        $command = new ProjectedCommand($this->definition(), $bus);
        $output = $this->createMock(ConsoleOutputInterface::class);
        $output->method('getErrorOutput')->willThrowException(new RuntimeException('sink failed'));

        self::assertSame(3, new ReflectionMethod($command, 'execute')->invoke($command, new ArrayInput([]), $output));
    }

    /** @return MockObject&CommandDefinitionInterface */
    private function definition(string $name = 'detect'): MockObject
    {
        $definition = $this->createMock(CommandDefinitionInterface::class);
        $definition->method('name')->willReturn(CommandItCommandName::fromString($name));
        $definition->method('description')->willReturn('A test command');
        $definition->method('arguments')->willReturn([]);
        $definition->method('options')->willReturn([]);
        return $definition;
    }

    /** @return MockObject&CommandBusInterface */
    private function bus(): MockObject
    {
        return $this->createMock(CommandBusInterface::class);
    }

    /** @return MockObject&CommandResultInterface */
    private function payloadResult(Result $result): MockObject
    {
        $commandResult = $this->createMock(CommandResultInterface::class);
        $commandResult->method('payload')->willReturn($result);
        return $commandResult;
    }

    public function testExecuteOutputFailureReturnsThree(): void
    {
        $definition = $this->definition();
        $bus = $this->bus();
        $result = new Result(CommandName::Detect, Status::Success, true);
        $bus->method('dispatch')->willReturn($this->payloadResult($result));

        $command = new ProjectedCommand($definition, $bus);
        $method = new ReflectionMethod($command, 'execute');

        $input = new ArrayInput([]);
        $output = $this->createMock(ConsoleOutputInterface::class);
        $output->method('writeln')->willThrowException(new RuntimeException('unavailable'));
        $output->method('getErrorOutput')->willReturn(new BufferedOutput());

        $exitCode = $method->invoke($command, $input, $output);
        self::assertSame(3, $exitCode);
    }

    public function testFormatTextWithConfiguration(): void
    {
        $definition = $this->definition();
        $command = new ProjectedCommand($definition, $this->bus());

        $explanation = new ConfigurationExplanation(
            ['paths' => ['src']],
            ['paths' => 'default'],
        );
        $result = new Result(
            CommandName::ConfigExplain,
            Status::Success,
            true,
            configuration: $explanation,
        );

        $method = new ReflectionMethod($command, 'formatText');

        $text = $method->invoke($command, $result);
        self::assertIsString($text);
        self::assertStringContainsString('config:explain: success', $text);
    }

    public function testFormatTextLabelsPartialFixApplicationAndAppliedPaths(): void
    {
        $definition = $this->definition();
        $command = new ProjectedCommand($definition, $this->bus());

        $result = new Result(
            CommandName::Fix,
            Status::Failed,
            false,
            counts: ['files' => 2, 'changes' => 2, 'applied' => 1],
            application: ApplicationStatus::Partial,
            changes: [new Change('a.php', 'rewrite')],
            appliedPaths: ['a.php'],
        );

        $method = new ReflectionMethod($command, 'formatText');

        $text = $method->invoke($command, $result);
        self::assertIsString($text);
        self::assertStringContainsString('application: partial', $text);
        self::assertStringContainsString('applied: "a.php"', $text);
        self::assertStringContainsString('"path":"a.php"', $text);
    }

    public function testExecuteAcceptsAlternateDiagnosticImplementation(): void
    {
        $definition = $this->definition();
        $bus = $this->bus();
        $result = new Result(
            CommandName::Detect,
            Status::Invalid,
            false,
            diagnostics: [
                new class (DiagnosticCode::Internal) implements DiagnosticInterface {
                    public function __construct(public DiagnosticCode $code)
                    {
                    }

                    /** @return array{code: string} */
                    public function jsonSerialize(): array
                    {
                        return ['code' => $this->code->value];
                    }
                },
            ],
        );
        $bus->method('dispatch')->willReturn($this->payloadResult($result));

        $command = new ProjectedCommand($definition, $bus);
        $method = new ReflectionMethod($command, 'execute');

        $input = new ArrayInput([]);
        $errors = new BufferedOutput();
        $output = $this->createMock(ConsoleOutputInterface::class);
        $output->method('getErrorOutput')->willReturn($errors);
        $output->expects($this->once())->method('writeln')->with('detect: invalid', OutputInterface::OUTPUT_RAW);

        $exitCode = $method->invoke($command, $input, $output);
        self::assertSame(2, $exitCode);
        self::assertSame(DiagnosticCode::Internal->message() . "\n", $errors->fetch());
    }

    public function testFormatTextAcceptsAlternateConfigurationExplanation(): void
    {
        $definition = $this->definition();
        $command = new ProjectedCommand($definition, $this->bus());

        $explanation = new class () implements ConfigurationExplanationInterface {
            /** @return array<string, array{value: mixed, origin: 'default'|'file'|'environment'|'cli'}> */
            public function jsonSerialize(): array
            {
                return ['output.format' => ['value' => 'json', 'origin' => 'default']];
            }
        };
        $result = new Result(
            CommandName::ConfigExplain,
            Status::Success,
            true,
            configuration: $explanation,
        );

        $method = new ReflectionMethod($command, 'formatText');

        $text = $method->invoke($command, $result);
        self::assertIsString($text);
        self::assertStringContainsString('config:explain: success', $text);
        self::assertStringContainsString('output.format: "json" (default)', $text);
    }

    public function testSerializePayloadNonArrayFindingsThrowsUnexpectedValueException(): void
    {
        $definition = $this->definition();
        $command = new ProjectedCommand($definition, $this->bus());

        $method = new ReflectionMethod($command, 'serializePayload');

        $payload = ['findings' => 'not-an-array'];
        $this->expectException(UnexpectedValueException::class);
        $method->invoke($command, $payload);
    }
}
