<?php

declare(strict_types=1);

use ItPack\CommandIt\Adapter\Common\RandomIdentifierGenerator;
use ItPack\CommandIt\Adapter\Common\SystemClock;
use ItPack\CommandIt\Adapter\Context\AmbientContextStorage;
use ItPack\CommandIt\Adapter\Memory\InMemoryCommandExecutionStorage;
use ItPack\CommandIt\Adapter\Reporting\CollectingExecutionReporter;
use ItPack\CommandIt\Application\CommandExecutionCoordinator;
use ItPack\CommandIt\Application\CommandExecutor;
use ItPack\CommandIt\Application\CommandRegistry;
use ItPack\CommandIt\Application\HandlerResolver;
use ItPack\CommandIt\Contract\Command\CommandBusInterface;
use ItPack\CommandIt\Contract\Command\CommandDefinitionInterface;
use ItPack\CommandIt\SDK\CommandDefinitionBuilder;
use ItPack\DisenchantItCommand\Command\CommandName;
use ItPack\DisenchantItCommand\Command\Handler;
use ItPack\DisenchantItCommand\Command\Registration;
use ItPack\DisenchantItCommand\Command\RequestInterface;
use ItPack\DisenchantItCommand\Command\Result;
use ItPack\DisenchantItCommand\Command\Status;
use ItPack\DisenchantItCommand\Command\UseCaseInterface;
use ItPack\DisenchantItCommand\Console\Application;
use ItPack\DisenchantItCommand\Console\ProjectedCommand;

require __DIR__ . '/../../../vendor/autoload.php';

$registry = new CommandRegistry();
new Registration(
    new CommandDefinitionBuilder(),
    static fn (CommandName $name, Closure|UseCaseInterface $useCase): Handler => new Handler($name, $useCase),
)->register($registry, CommandName::Detect, static fn (RequestInterface $request): Result => new Result(
    $request->command,
    Status::Success,
    true,
    counts: [
        'absent' => (int) ($request->excludes === null),
        'ordered' => (int) ($request->excludes === ['first', 'second']),
    ],
    outputFormat: 'json',
));
$bus = new CommandExecutor(
    $registry,
    new HandlerResolver($registry),
    new CommandExecutionCoordinator(new CollectingExecutionReporter()),
    new AmbientContextStorage(),
    new InMemoryCommandExecutionStorage(),
    new SystemClock(),
    new RandomIdentifierGenerator(),
);
exit(new Application(
    $registry,
    $bus,
    'test',
    static fn (CommandDefinitionInterface $definition, CommandBusInterface $bus): ProjectedCommand =>
        new ProjectedCommand($definition, $bus),
)->run());
