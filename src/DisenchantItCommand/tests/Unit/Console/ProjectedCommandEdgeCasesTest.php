<?php

declare(strict_types=1);

namespace Tests\Unit\Console;

use ItPack\CommandIt\Contract\Command\CommandBusInterface;
use ItPack\CommandIt\Contract\Command\CommandDefinitionInterface;
use ItPack\CommandIt\Contract\Command\CommandResultInterface;
use ItPack\CommandIt\Domain\ValueObject\CommandName as CommandItCommandName;
use ItPack\DisenchantItCommand\Command\CommandName;
use ItPack\DisenchantItCommand\Command\ConfigurationExplanation;
use ItPack\DisenchantItCommand\Command\ConfigurationExplanationInterface;
use ItPack\DisenchantItCommand\Command\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\DiagnosticInterface;
use ItPack\DisenchantItCommand\Command\Result;
use ItPack\DisenchantItCommand\Command\Status;
use ItPack\DisenchantItCommand\Console\ProjectedCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use UnexpectedValueException;

#[CoversClass(ProjectedCommand::class)]
final class ProjectedCommandEdgeCasesTest extends TestCase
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
        $output = new ConsoleOutput(OutputInterface::VERBOSITY_NORMAL);

        $exitCode = $method->invoke($command, $input, $output);
        self::assertSame(2, $exitCode);
    }

    public function testFormatTextAcceptsAlternateConfigurationExplanation(): void
    {
        $definition = $this->definition();
        $command = new ProjectedCommand($definition, $this->bus());

        $explanation = new class () implements ConfigurationExplanationInterface {
            /** @return array<string, array{value: string, origin: string}> */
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
