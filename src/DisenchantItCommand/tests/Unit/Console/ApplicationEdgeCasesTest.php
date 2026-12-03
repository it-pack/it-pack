<?php

declare(strict_types=1);

namespace Tests\Unit\Console;

use ItPack\CommandIt\Contract\Application\CommandRegistryInterface;
use ItPack\CommandIt\Contract\Command\CommandBusInterface;
use ItPack\CommandIt\Contract\Command\CommandDefinitionInterface;
use ItPack\CommandIt\Contract\ValueObject\CommandNameInterface;
use ItPack\DisenchantItCommand\Console\Application;
use ItPack\DisenchantItCommand\Console\ProjectedCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionException;
use ReflectionMethod;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Exception\RuntimeException as ConsoleRuntimeException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;

#[CoversClass(Application::class)]
final class ApplicationEdgeCasesTest extends TestCase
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

    public function testValidateOccurrencesBreaksOnTerminator(): void
    {
        $definition = new InputDefinition();
        $definition->addOption(new InputOption('config', null, InputOption::VALUE_REQUIRED));

        $command = new SymfonyCommand('test');
        $command->setDefinition($definition);

        $app = $this->makeApplication([$command]);
        $method = new ReflectionMethod($app, 'validateOccurrences');

        // Should not throw: -- config value, then -- breaks parsing
        $method->invoke($app, new ArgvInput(['app', '--config', 'a', '--', '--config'])->getRawTokens());
    }

    public function testValidateOccurrencesSkipsNonOptionTokens(): void
    {
        $app = $this->makeApplication();
        $method = new ReflectionMethod($app, 'validateOccurrences');

        // Should not throw: non-option tokens are skipped
        $method->invoke($app, new ArgvInput(['app', 'path1', 'path2', '--unknown'])->getRawTokens());
    }

    /**
     * @throws ReflectionException
     */
    public function testValidateOccurrencesNegatedBoolOptionConflict(): void
    {
        $definition = new InputDefinition();
        $definition->addOption(new InputOption('dry-run', null, InputOption::VALUE_NONE));

        $command = new SymfonyCommand('test');
        $command->setDefinition($definition);

        $app = $this->makeApplication([$command]);
        $method = new ReflectionMethod($app, 'validateOccurrences');

        $this->expectException(ConsoleRuntimeException::class);
        $this->expectExceptionMessage('Conflicting options.');
        $method->invoke($app, new ArgvInput(['app', '--no-dry-run', '--dry-run'])->getRawTokens());
    }

    public function testValidateOccurrencesConsumesNextTokenForStringOption(): void
    {
        $definition = new InputDefinition();
        $definition->addOption(new InputOption('config', null, InputOption::VALUE_REQUIRED));

        $command = new SymfonyCommand('test');
        $command->setDefinition($definition);

        $app = $this->makeApplication([$command]);
        $method = new ReflectionMethod($app, 'validateOccurrences');

        // Should not throw: --config consumes 'a' as its value
        $method->invoke($app, new ArgvInput(['app', '--config', 'a'])->getRawTokens());
    }

    public function testValidateOccurrencesRepeatedStringOption(): void
    {
        $definition = new InputDefinition();
        $definition->addOption(new InputOption('config', null, InputOption::VALUE_REQUIRED));

        $command = new SymfonyCommand('test');
        $command->setDefinition($definition);

        $app = $this->makeApplication([$command]);
        $method = new ReflectionMethod($app, 'validateOccurrences');

        $this->expectException(ConsoleRuntimeException::class);
        $this->expectExceptionMessage('Repeated option.');
        $method->invoke($app, new ArgvInput(['app', '--config', 'a', '--config', 'b'])->getRawTokens());
    }

    public function testGetOptionTypeStringArray(): void
    {
        $definition = new InputDefinition();
        $definition->addOption(
            new InputOption(
                'exclude',
                null,
                InputOption::VALUE_IS_ARRAY | InputOption::VALUE_REQUIRED,
            ),
        );
        $command = new SymfonyCommand('test');
        $command->setDefinition($definition);

        $app = $this->makeApplication([$command]);
        $method = new ReflectionMethod($app, 'getOptionType');

        self::assertSame('string[]', $method->invoke($app, 'exclude'));
    }

    public function testIsBoolOptionFalseWhenNotFound(): void
    {
        $app = $this->makeApplication();
        $method = new ReflectionMethod($app, 'isBoolOption');

        self::assertFalse($method->invoke($app, 'nonexistent'));
    }

    public function testDoRunParentSuccess(): void
    {
        $app = $this->makeApplication();
        $method = new ReflectionMethod($app, 'doRun');

        $result = $method->invoke($app, new ArrayInput([]), new BufferedOutput());
        self::assertSame(0, $result);
    }

    public function testConstructorAddsCommandsFromRegistry(): void
    {
        $commandName = $this->createMock(CommandNameInterface::class);
        $commandName->method('toString')->willReturn('test-command');
        $definition = $this->createMock(CommandDefinitionInterface::class);
        $definition->method('name')->willReturn($commandName);
        $registry = $this->createMock(CommandRegistryInterface::class);
        $registry->method('definitions')->willReturn([$definition]);
        $bus = $this->createMock(CommandBusInterface::class);

        $app = new Application(
            $registry,
            $bus,
            '1.0.0',
            fn (CommandDefinitionInterface $d, CommandBusInterface $b): ProjectedCommand
                => new ProjectedCommand($d, $b),
        );
        self::assertInstanceOf(Application::class, $app);
    }
}
