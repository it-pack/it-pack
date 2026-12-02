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
use ItPack\DisenchantIt\Contract\Reporting\ExecutionRecorderInterface;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use ItPack\DisenchantItCommand\Adapter\DefaultStreamAccess;
use ItPack\DisenchantItCommand\Adapter\InitialConfigurationWriter;
use ItPack\DisenchantItCommand\Adapter\RequestConfigurationResolver;
use ItPack\DisenchantItCommand\Adapter\SourceReader;
use ItPack\DisenchantItCommand\Command\Dispatch\Handler;
use ItPack\DisenchantItCommand\Command\Dispatch\Registration;
use ItPack\DisenchantItCommand\Command\Report\ConsoleReportLimitInterface;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\ResultFactory;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use ItPack\DisenchantItCommand\Command\UseCase\CheckUseCase;
use ItPack\DisenchantItCommand\Command\UseCase\ConfigurationOutput;
use ItPack\DisenchantItCommand\Command\UseCase\ConfigurationUseCase;
use ItPack\DisenchantItCommand\Command\UseCase\DetectionConfigurationValidator;
use ItPack\DisenchantItCommand\Command\UseCase\DetectionUseCase;
use ItPack\DisenchantItCommand\Command\UseCase\FixUseCase;
use ItPack\DisenchantItCommand\Command\UseCase\InitUseCase;
use ItPack\DisenchantItCommand\Command\UseCase\UseCaseInterface;
use ItPack\DisenchantItCommand\Console\Application;
use ItPack\DisenchantItCommand\Console\ProjectedCommand;
use ItPack\DisenchantItCommand\Contract\ApplicationFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ApplicationInterface;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use ItPack\DisenchantItCommand\Contract\SourceLimits;
use ItPack\DisenchantItCommand\Factory\DetectionDisenchanterFactory;
use ItPack\DisenchantItCommand\Factory\ProductionSourceDiscovery;
use JsonSchema\Validator;
use Throwable;

final class ApplicationFactory implements ApplicationFactoryInterface
{
    private readonly DetectionDisenchanterFactory $detectionFactory;

    /** @param ?Closure(string): void $recorderHealth */
    public function __construct(
        ?ExecutionRecorderInterface $recorder = null,
        ?Closure $recorderHealth = null,
        int $recorderLimit = DetectionDisenchanterFactory::DEFAULT_LIMIT,
    ) {
        $this->detectionFactory = new DetectionDisenchanterFactory($recorder, $recorderHealth, $recorderLimit);
    }

    public function build(): ApplicationInterface
    {
        $registry = new CommandRegistry();
        $registration = new Registration(
            new CommandDefinitionBuilder(),
            static fn (CommandName $name, Closure|UseCaseInterface $useCase): Handler => new Handler($name, $useCase),
        );
        $directory = $this->normalizedDirectory();
        $environment = $this->loadEnvironment();
        $resolver = $this->buildResolver();

        foreach (CommandName::cases() as $name) {
            $registration->register(
                $registry,
                $name,
                $this->buildUseCase(
                    $resolver,
                    $directory,
                    $environment,
                    $name,
                ),
            );
        }

        $bus = $this->buildBus($registry);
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

    private function normalizedDirectory(): string
    {
        $directory = getcwd();

        return $directory === false ? '' : $directory;
    }

    /** @return array<string, string> */
    private function loadEnvironment(): array
    {
        $environment = [];
        foreach (['DISENCHANT_MIN_OCCURRENCES', 'DISENCHANT_VERIFY_SYNTAX'] as $key) {
            $value = getenv($key);
            if ($value !== false) {
                $environment[$key] = $value;
            }
        }

        return $environment;
    }

    private function buildResolver(): ConfigurationResolver
    {
        return new ConfigurationResolver(
            new ConfigurationJsonDecoder(
                new Validator(),
            ),
            new ConfigurationDocumentFactory(),
            new ConfigurationPipeline(),
        );
    }

    private function buildBus(CommandRegistry $registry): CommandExecutor
    {
        return new CommandExecutor(
            $registry,
            new HandlerResolver($registry),
            new CommandExecutionCoordinator(new CollectingExecutionReporter()),
            new AmbientContextStorage(),
            new InMemoryCommandExecutionStorage(),
            new SystemClock(),
            new RandomIdentifierGenerator(),
        );
    }

    /**
     * @param array<string, string> $environment
     */
    private function buildUseCase(
        ConfigurationResolverInterface $resolver,
        string $directory,
        array $environment,
        CommandName $name,
    ): Closure {
        return match ($name) {
            CommandName::Init => static fn (RequestInterface $request): ResultInterface => new InitUseCase(
                new InitialConfigurationWriter(new DefaultStreamAccess()),
                $directory,
                new ResultFactory($request->format ?? OutputFormat::DEFAULT),
            )($request),
            CommandName::ConfigValidate,
            CommandName::ConfigExplain => function (RequestInterface $request) use (
                $resolver,
                $directory,
                $environment,
            ): ResultInterface {
                $cached = new RequestConfigurationResolver($resolver);
                $format = $request->format ?? OutputFormat::DEFAULT;
                $limit = ConsoleReportLimitInterface::DEFAULT_BYTES;
                if ($this->shouldResolveConfig($request)) {
                    try {
                        $resolved = $cached->resolve($directory, $request->config, $environment);
                        $limit = $this->reportLimit($resolved);
                        [, $format] = new ConfigurationOutput()->apply($resolved, $request->format);
                    } catch (Throwable) {
                        // The use case maps the same resolution or validation failure to a diagnostic.
                    }
                }

                return new ConfigurationUseCase(
                    $cached,
                    $directory,
                    new ResultFactory(OutputFormat::isValid($format) ? $format : OutputFormat::DEFAULT, $limit),
                    $environment,
                )($request);
            },
            CommandName::Detect => function (RequestInterface $request) use (
                $resolver,
                $directory,
                $environment,
            ): ResultInterface {
                $cached = new RequestConfigurationResolver($resolver);
                $resolved = $this->resolveSourceFormatAndLimit($cached, $directory, $environment, $request);
                $resultFactory = new ResultFactory($resolved['format'] ?? OutputFormat::DEFAULT, $resolved['limit']);

                try {
                    return new DetectionUseCase(
                        $cached,
                        ProductionSourceDiscovery::factory(),
                        new SourceReader($directory),
                        $this->detectionFactory,
                        $directory,
                        $directory,
                        $resultFactory,
                        $environment,
                        new SourceLimits(),
                    )($request);
                } catch (Throwable) {
                    return $this->internalFailure($request);
                }
            },
            CommandName::Check,
            CommandName::Fix => function (RequestInterface $request) use (
                $resolver,
                $directory,
                $environment,
            ): ResultInterface {
                $cached = new RequestConfigurationResolver($resolver);
                $resolved = $this->resolveSourceFormatAndLimit($cached, $directory, $environment, $request);
                $resultFactory = new ResultFactory($resolved['format'] ?? OutputFormat::DEFAULT, $resolved['limit']);

                try {
                    $useCaseClass = $request->command === CommandName::Check
                        ? CheckUseCase::class
                        : FixUseCase::class;
                    return new $useCaseClass(
                        $cached,
                        ProductionSourceDiscovery::factory(),
                        new SourceReader($directory),
                        $this->detectionFactory,
                        $directory,
                        $directory,
                        $resultFactory,
                        $environment,
                        new SourceLimits(),
                    )($request);
                } catch (Throwable) {
                    return $this->internalFailure($request);
                }
            },
        };
    }

    private function shouldResolveConfig(RequestInterface $request): bool
    {
        return $request->paths === null && $request->excludes === null && $request->dryRun === null;
    }

    /** @param array{values: array<string, mixed>, origins: array<string, string>} $resolved */
    private function reportLimit(array $resolved): int
    {
        $output = $resolved['values']['output'] ?? null;
        $limit = is_array($output) ? ($output['maxReportBytes'] ?? null) : null;
        return is_int($limit) && $limit >= 1 && $limit <= ConsoleReportLimitInterface::MAX_BYTES
            ? $limit : ConsoleReportLimitInterface::DEFAULT_BYTES;
    }

    /**
     * @param array<string, string> $environment
     * @return array{format: ?string, limit: int}
     */
    private function resolveSourceFormatAndLimit(
        RequestConfigurationResolver $cached,
        string $directory,
        array $environment,
        RequestInterface $request,
    ): array {
        $limit = ConsoleReportLimitInterface::DEFAULT_BYTES;
        $format = null;
        try {
            $resolved = $cached->resolve(
                $directory,
                $request->config,
                $environment,
                $request->paths,
                $request->excludes,
            );
            $limit = $this->reportLimit($resolved);
            if ($request->command === CommandName::Detect) {
                $format = $this->resolveDetectFormat($cached, $directory, $environment, $request);
            } else {
                [$format] = new DetectionConfigurationValidator()->validate($resolved['values']);
            }
        } catch (Throwable) {
            // The use case reports resolution failures.
            if ($request->command === CommandName::Detect) {
                $format = $this->resolveDetectFormat($cached, $directory, $environment, $request);
            }
        }

        return ['format' => $format, 'limit' => $limit];
    }

    private function internalFailure(RequestInterface $request): ResultInterface
    {
        return new ResultFactory($request->format ?? OutputFormat::DEFAULT)->withDiagnosticCodes(
            $request->command,
            Status::Failed,
            false,
            diagnostics: [DiagnosticCode::Internal],
        );
    }

    /**
     * @param array<string, string> $environment
     */
    private function resolveDetectFormat(
        RequestConfigurationResolver $cached,
        string $directory,
        array $environment,
        RequestInterface $request,
    ): string {
        $outputFormat = $request->format ?? OutputFormat::DEFAULT;

        if ($request->format !== null && !OutputFormat::isValid($request->format)) {
            return $outputFormat;
        }

        return $this->chooseDetectFormat(
            $request,
            $this->resolveConfiguredFormat($cached, $directory, $environment, $request),
        );
    }

    private function chooseDetectFormat(RequestInterface $request, ?string $configuredFormat): string
    {
        if ($request->format !== null) {
            return $request->format;
        }

        return $configuredFormat ?? OutputFormat::DEFAULT;
    }

    /**
     * @param array<string, string> $environment
     * @return ?string
     */
    private function resolveConfiguredFormat(
        RequestConfigurationResolver $cached,
        string $directory,
        array $environment,
        RequestInterface $request,
    ): ?string {
        try {
            $configuration = $cached->resolve(
                $directory,
                $request->config,
                $environment,
                $request->paths,
                $request->excludes,
            );
            [$configuredFormat] = new DetectionConfigurationValidator()->validate(
                $configuration['values'],
            );

            return $configuredFormat;
        } catch (Throwable) {
            return null;
        }
    }
}
