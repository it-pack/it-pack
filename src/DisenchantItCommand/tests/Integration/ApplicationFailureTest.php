<?php

declare(strict_types=1);

namespace Tests\Integration;

use Closure;
use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use ItPack\CommandIt\Application\CommandRegistry;
use ItPack\CommandIt\Contract\Command\CommandBusInterface;
use ItPack\CommandIt\Contract\Command\CommandDefinitionInterface;
use ItPack\CommandIt\SDK\CommandDefinitionBuilder;
use ItPack\DisenchantItCommand\Command\Dispatch\Handler;
use ItPack\DisenchantItCommand\Command\Dispatch\Registration;
use ItPack\DisenchantItCommand\Command\Report\Result;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use ItPack\DisenchantItCommand\Command\UseCase\UseCaseInterface;
use ItPack\DisenchantItCommand\Console\Application;
use ItPack\DisenchantItCommand\Console\ProjectedCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Exception\RuntimeException as ConsoleRuntimeException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Throwable;

final class ApplicationFailureTest extends TestCase
{
    /** @param list<string> $arguments */
    #[DataProvider('invalidOptions')]
    #[CodeceptionDataProvider('invalidOptions')]
    public function testInvalidOptionOccurrencesAreReportedBeforeDispatch(array $arguments): void
    {
        $error = new BufferedOutput();
        $output = $this->createMock(ConsoleOutputInterface::class);
        $output->method('getErrorOutput')->willReturn($error);
        $bus = $this->createMock(CommandBusInterface::class);
        $registry = new CommandRegistry();
        new Registration(
            new CommandDefinitionBuilder(),
            static fn (CommandName $name, Closure|UseCaseInterface $useCase): Handler => new Handler($name, $useCase),
        )->register(
            $registry,
            CommandName::Fix,
            static fn (RequestInterface $request): Result => new Result($request->command, Status::Success, true),
        );
        $bus->expects($this->never())->method('dispatch');
        $application = $this->application($registry, $bus);

        self::assertSame(2, $application->doRun(new ArgvInput(['disenchant', 'fix', ...$arguments]), $output));
        self::assertSame("Invalid command or options. Use --help for usage.\n", $error->fetch());
    }

    /** @return iterable<string, array{list<string>}> */
    public static function invalidOptions(): iterable
    {
        yield 'repeated scalar' => [['--config=one', '--config', 'two']];
        yield 'boolean conflict' => [['--no-dry-run', '--dry-run']];
    }

    #[DataProvider('failures')]
    #[CodeceptionDataProvider('failures')]
    public function testExceptionsAreMappedToExitAndErrorOutput(Throwable $failure, int $exit, string $diagnostic): void
    {
        $input = $this->createMock(InputInterface::class);
        $input->method('getFirstArgument')->willThrowException($failure);
        $error = new BufferedOutput();
        $output = $this->createMock(ConsoleOutputInterface::class);
        $output->method('getErrorOutput')->willReturn($error);
        $application = $this->application(new CommandRegistry(), $this->createMock(CommandBusInterface::class));

        self::assertSame($exit, $application->doRun($input, $output));
        self::assertSame($diagnostic . "\n", $error->fetch());
    }

    /** @return iterable<string, array{Throwable, int, string}> */
    public static function failures(): iterable
    {
        yield 'usage' => [
            new ConsoleRuntimeException('sensitive'), 2, 'Invalid command or options. Use --help for usage.',
        ];
        yield 'internal' => [new RuntimeException('sensitive'), 3, 'An unexpected error occurred.'];
    }

    public function testErrorOutputFailureMapsToInternalFailure(): void
    {
        $input = $this->createMock(InputInterface::class);
        $input->method('getFirstArgument')->willThrowException(new ConsoleRuntimeException('invalid'));
        $output = $this->createMock(ConsoleOutputInterface::class);
        $output->method('getErrorOutput')->willThrowException(new RuntimeException('unavailable'));
        $application = $this->application(new CommandRegistry(), $this->createMock(CommandBusInterface::class));

        self::assertSame(3, $application->doRun($input, $output));
    }

    public function testNonConsoleOutputReceivesNoDiagnostic(): void
    {
        $input = $this->createMock(InputInterface::class);
        $input->method('getFirstArgument')->willThrowException(new RuntimeException('sensitive'));
        $output = new BufferedOutput();
        $application = $this->application(new CommandRegistry(), $this->createMock(CommandBusInterface::class));

        self::assertSame(3, $application->doRun($input, $output));
        self::assertSame('', $output->fetch());
    }

    private function application(CommandRegistry $registry, CommandBusInterface $bus): Application
    {
        return new Application(
            $registry,
            $bus,
            'test',
            static fn (CommandDefinitionInterface $definition, CommandBusInterface $bus): ProjectedCommand
                => new ProjectedCommand($definition, $bus),
        );
    }
}
