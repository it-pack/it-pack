<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\SDK;

use Closure;
use Composer\InstalledVersions;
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
use ItPack\ConfigureIt\Core\ConfigurationDocumentFactory;
use ItPack\ConfigureIt\Core\ConfigurationPipeline;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use ItPack\DisenchantItCommand\Adapter\DefaultStreamAccess;
use ItPack\DisenchantItCommand\Adapter\InitialConfigurationWriter;
use ItPack\DisenchantItCommand\Adapter\SourceReader;
use ItPack\DisenchantItCommand\Command\Dispatch\Handler;
use ItPack\DisenchantItCommand\Command\Dispatch\Registration;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\ResultFactory;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use ItPack\DisenchantItCommand\Command\UseCase\ConfigurationUseCase;
use ItPack\DisenchantItCommand\Command\UseCase\DetectionUseCase;
use ItPack\DisenchantItCommand\Command\UseCase\InitUseCase;
use ItPack\DisenchantItCommand\Command\UseCase\UseCaseInterface;
use ItPack\DisenchantItCommand\Console\Application;
use ItPack\DisenchantItCommand\Console\ProjectedCommand;
use ItPack\DisenchantItCommand\Contract\ApplicationFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ApplicationInterface;
use ItPack\DisenchantItCommand\Contract\SourceLimits;
use ItPack\DisenchantItCommand\Factory\DisenchanterFactory;
use ItPack\DisenchantItCommand\Factory\ProductionSourceDiscovery;
use JsonSchema\Validator;
use Throwable;

final class ApplicationFactory implements ApplicationFactoryInterface
{
    public function build(): ApplicationInterface
    {
        $registry = new CommandRegistry();
        $registration = new Registration(
            new CommandDefinitionBuilder(),
            static fn (CommandName $name, Closure|UseCaseInterface $useCase): Handler => new Handler($name, $useCase),
        );
        $directory = getcwd();
        $environment = [];
        foreach (['DISENCHANT_MIN_OCCURRENCES', 'DISENCHANT_VERIFY_SYNTAX'] as $key) {
            $value = getenv($key);
            if ($value !== false) {
                $environment[$key] = $value;
            }
        }
        $directory = $directory === false ? '' : $directory;

        $resolver = new ConfigurationResolver(
            new ConfigurationJsonDecoder(
                new Validator(),
            ),
            new ConfigurationDocumentFactory(),
            new ConfigurationPipeline(),
        );

        $configuration = new ConfigurationUseCase($resolver, $directory, $environment);

        $resultFactory = new ResultFactory();

        foreach (CommandName::cases() as $name) {
            $useCase = match ($name) {
                CommandName::Init => new InitUseCase(
                    new InitialConfigurationWriter(
                        new DefaultStreamAccess(),
                    ),
                    $directory,
                    $resultFactory,
                ),
                CommandName::ConfigValidate,
                CommandName::ConfigExplain => $configuration,
                CommandName::Detect => static function (RequestInterface $request) use (
                    $resolver,
                    $directory,
                    $environment,
                    $resultFactory,
                ): ResultInterface {
                    $outputFormat = $request->format ?? OutputFormat::DEFAULT;
                    try {
                        return new DetectionUseCase(
                            $resolver,
                            ProductionSourceDiscovery::factory(),
                            new SourceReader($directory),
                            new DisenchanterFactory(),
                            $directory,
                            $directory,
                            $environment,
                            new SourceLimits(),
                            $resultFactory,
                        )($request);
                    } catch (Throwable) {
                        return $resultFactory->withDiagnosticCodes(
                            CommandName::Detect,
                            Status::Failed,
                            false,
                            diagnostics: [DiagnosticCode::Internal],
                            outputFormat: $outputFormat,
                        );
                    }
                },
                default => static fn (RequestInterface $request): ResultInterface =>
                    $resultFactory->withDiagnosticCodes(
                        $request->command,
                        Status::Failed,
                        false,
                        diagnostics: [DiagnosticCode::Internal],
                    ),
            };

            $registration->register($registry, $name, $useCase);
        }

        $bus = new CommandExecutor(
            $registry,
            new HandlerResolver($registry),
            new CommandExecutionCoordinator(new CollectingExecutionReporter()),
            new AmbientContextStorage(),
            new InMemoryCommandExecutionStorage(),
            new SystemClock(),
            new RandomIdentifierGenerator(),
        );

        $version = InstalledVersions::getPrettyVersion(
            'it-pack/disenchant-it-command',
        ) ?? 'development';

        return new Application(
            $registry,
            $bus,
            $version,
            static fn (CommandDefinitionInterface $definition, CommandBusInterface $bus): ProjectedCommand
            => new ProjectedCommand($definition, $bus),
        );
    }
}
