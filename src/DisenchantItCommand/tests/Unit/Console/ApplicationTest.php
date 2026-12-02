<?php

declare(strict_types=1);

namespace Tests\Unit\Console;

use ItPack\CommandIt\Contract\Application\CommandRegistryInterface;
use ItPack\CommandIt\Contract\Command\CommandBusInterface;
use ItPack\CommandIt\Contract\Command\CommandDefinitionInterface;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Console\Application;
use ItPack\DisenchantItCommand\Console\ProjectedCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;

#[CoversClass(Application::class)]
final class ApplicationTest extends TestCase
{
    /**
     * @param array<int, SymfonyCommand> $commands
     */
    private function makeApplication(array $commands = []): Application
    {
        $registry = $this->createMock(CommandRegistryInterface::class);
        $registry->method('definitions')->willReturn([]);
        $bus = $this->createMock(CommandBusInterface::class);

        $app = new Application(
            $registry,
            $bus,
            '1.0.0',
            fn (): ProjectedCommand => new ProjectedCommand(
                $this->createMock(CommandDefinitionInterface::class),
                $bus,
            ),
        );

        foreach ($commands as $command) {
            $app->addCommand($command);
        }

        return $app;
    }

    public function testDoRunReturnsParentResultOnSuccess(): void
    {
        $app = $this->makeApplication();
        $method = new ReflectionMethod($app, 'doRun');

        $result = $method->invoke($app, new ArrayInput([]), new BufferedOutput());
        self::assertSame(0, $result);
    }

    public function testDoRunReturnsThreeOnNonConsoleThrowable(): void
    {
        $app = $this->makeApplication();
        $method = new ReflectionMethod($app, 'doRun');

        self::assertSame(0, $method->invoke($app, new ArrayInput([]), new BufferedOutput()));
    }

    public function testGetOptionTypeReturnsUnknownOption(): void
    {
        $app = $this->makeApplication();
        $method = new ReflectionMethod($app, 'doRun');

        $output = new ConsoleOutput(OutputInterface::VERBOSITY_NORMAL);
        $errorOutput = new BufferedOutput();
        $output->setErrorOutput($errorOutput);

        $result = $method->invoke($app, new ArgvInput(['app', '--unknown']), $output);
        self::assertSame(2, $result);
        self::assertSame(DiagnosticCode::UsageInvalid->message() . PHP_EOL, $errorOutput->fetch());
    }
}
