<?php

declare(strict_types=1);

namespace Tests\Unit\Console;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use ItPack\CommandIt\Contract\Command\CommandBusInterface;
use ItPack\CommandIt\Contract\Command\CommandDefinitionInterface;
use ItPack\CommandIt\Contract\Command\CommandResultInterface;
use ItPack\CommandIt\Domain\ValueObject\CommandName as CommandItCommandName;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\Finding;
use ItPack\DisenchantItCommand\Command\Report\Result;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Console\ProjectedCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[CoversClass(ProjectedCommand::class)]
final class ProjectedCommandTest extends TestCase
{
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

    public function testExecuteReturnsSuccessForJsonResult(): void
    {
        $definition = $this->definition();
        $bus = $this->bus();
        $bus->method('dispatch')->willReturn($this->payloadResult(
            new Result(CommandName::Detect, Status::Success, true),
        ));

        $command = new ProjectedCommand($definition, $bus);
        $method = new ReflectionMethod($command, 'execute');

        $input = new ArrayInput([]);
        $output = new BufferedOutput();

        $exitCode = $method->invoke($command, $input, $output);
        self::assertSame(0, $exitCode);
    }

    public function testExecuteReturnsUsageInvalidForBadFormat(): void
    {
        $definition = $this->definition();
        $bus = $this->bus();
        $bus->method('dispatch')->willReturn($this->payloadResult(
            new Result(CommandName::Detect, Status::Success, true),
        ));

        $command = new ProjectedCommand($definition, $bus);
        $method = new ReflectionMethod($command, 'execute');

        $input = $this->createMock(InputInterface::class);
        $input->method('getArguments')->willReturn([]);
        $input->method('getOptions')->willReturn(['format' => 'invalid']);
        $output = new ConsoleOutput(OutputInterface::VERBOSITY_NORMAL);
        $errors = new BufferedOutput();
        $output->setErrorOutput($errors);

        $exitCode = $method->invoke($command, $input, $output);
        self::assertSame(2, $exitCode);
        self::assertSame(DiagnosticCode::UsageInvalid->message() . PHP_EOL, $errors->fetch());
    }

    #[DataProvider('reportFormats')]
    #[CodeceptionDataProvider('reportFormats')]
    public function testExecuteReturnsThreeOnReportLimit(string $format): void
    {
        $definition = $this->definition();
        $bus = $this->bus();

        $input = new ArrayInput([]);
        $errors = new BufferedOutput();
        $consoleOutput = $this->createMock(ConsoleOutputInterface::class);
        $consoleOutput->expects($this->never())->method('writeln');
        $consoleOutput->method('getErrorOutput')->willReturn($errors);

        $largeResult = new Result(
            CommandName::Detect,
            Status::Success,
            true,
            findings: array_fill(0, 10000, new Finding(str_repeat('a/', 1000) . 'file.php')),
            outputFormat: $format,
        );
        $bus->method('dispatch')->willReturn($this->payloadResult($largeResult));

        $command = new ProjectedCommand($definition, $bus);
        $method = new ReflectionMethod($command, 'execute');

        $exitCode = $method->invoke($command, $input, $consoleOutput);
        self::assertSame(3, $exitCode);
        self::assertSame(DiagnosticCode::ReportLimit->message() . PHP_EOL, $errors->fetch());
    }

    /** @return array<string, array{string}> */
    public static function reportFormats(): array
    {
        return ['text' => ['text'], 'json' => ['json']];
    }

    public function testExecuteReturnsThreeOnOutputError(): void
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

    public function testFormatTextProducesExpectedOutput(): void
    {
        $definition = $this->definition();
        $command = new ProjectedCommand($definition, $this->bus());

        $result = new Result(
            CommandName::Detect,
            Status::Success,
            true,
            counts: ['files' => 3],
            findings: [new Finding('src/a.php', 1, 'key')],
        );

        $method = new ReflectionMethod($command, 'formatText');

        $text = $method->invoke($command, $result);
        self::assertIsString($text);
        self::assertStringContainsString('detect: success', $text);
        self::assertStringContainsString('files: 3', $text);
    }

    public function testSerializePayloadProducesValidJson(): void
    {
        $definition = $this->definition();
        $command = new ProjectedCommand($definition, $this->bus());

        $method = new ReflectionMethod($command, 'serializePayload');

        $payload = ['command' => 'detect', 'status' => 'success', 'complete' => true];
        $json = $method->invoke($command, $payload);
        self::assertSame('{"command":"detect","status":"success","complete":true}', $json);
    }

    public function testSerializePayloadDoesNotEnforceLimitBeforeRendering(): void
    {
        $definition = $this->definition();
        $command = new ProjectedCommand($definition, $this->bus());

        $method = new ReflectionMethod($command, 'serializePayload');

        $largePayload = ['data' => str_repeat('a', 10 * 1024 * 1024 + 1)];
        $json = $method->invoke($command, $largePayload);
        self::assertIsString($json);
        self::assertGreaterThan(10 * 1024 * 1024, strlen($json));
    }

    public function testWriteReportLimitWritesToErrorOutput(): void
    {
        $definition = $this->definition();
        $command = new ProjectedCommand($definition, $this->bus());

        $method = new ReflectionMethod($command, 'writeReportLimit');
        $consoleOutput = new ConsoleOutput(OutputInterface::VERBOSITY_NORMAL);
        $errors = new BufferedOutput();
        $consoleOutput->setErrorOutput($errors);

        $method->invoke($command, $consoleOutput);
        self::assertSame(DiagnosticCode::ReportLimit->message() . PHP_EOL, $errors->fetch());
    }

    public function testErrorOutputRequiresConsoleOutput(): void
    {
        $definition = $this->definition();
        $command = new ProjectedCommand($definition, $this->bus());

        $method = new ReflectionMethod($command, 'errorOutput');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A separate diagnostic stream is required.');
        $method->invoke($command, new BufferedOutput());
    }

    public function testWriteSkipsInQuietMode(): void
    {
        $definition = $this->definition();
        $command = new ProjectedCommand($definition, $this->bus());

        $method = new ReflectionMethod($command, 'write');

        $output = new BufferedOutput();
        $output->setVerbosity(OutputInterface::VERBOSITY_QUIET);

        $method->invoke($command, $output, 'test message');
        self::assertSame('', $output->fetch());
    }

    public function testWriteWritesNormally(): void
    {
        $definition = $this->definition();
        $command = new ProjectedCommand($definition, $this->bus());

        $method = new ReflectionMethod($command, 'write');

        $output = new BufferedOutput();
        $method->invoke($command, $output, 'test message');
        self::assertStringContainsString('test message', $output->fetch());
    }
}
