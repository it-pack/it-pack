<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\SDK;

use Closure;
use Composer\InstalledVersions;
use InvalidArgumentException;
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
use ItPack\ConfigureIt\Adapter\EnvReader;
use ItPack\ConfigureIt\Adapter\EnvSource;
use ItPack\ConfigureIt\Core\ConfigurationDocumentFactory;
use ItPack\ConfigureIt\Core\ConfigurationPipeline;
use ItPack\ConfigureIt\Exception\ReadException;
use ItPack\DisenchantIt\Contract\Reporting\ExecutionRecorderInterface;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use ItPack\DisenchantItCommand\Adapter\ConfigurationNetteSchema;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use ItPack\DisenchantItCommand\Adapter\DefaultStreamAccess;
use ItPack\DisenchantItCommand\Adapter\InitialConfigurationWriter;
use ItPack\DisenchantItCommand\Adapter\PhpSyntaxVerifier;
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
use ItPack\DisenchantItCommand\Command\UseCase\SourceConfigurationValidator;
use ItPack\DisenchantItCommand\Command\UseCase\UseCaseInterface;
use ItPack\DisenchantItCommand\Console\Application;
use ItPack\DisenchantItCommand\Console\ProjectedCommand;
use ItPack\DisenchantItCommand\Contract\ApplicationFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ApplicationInterface;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use ItPack\DisenchantItCommand\Contract\SourceLimits;
use ItPack\DisenchantItCommand\Factory\DetectionDisenchanterFactory;
use ItPack\DisenchantItCommand\Factory\ProductionSourceDiscovery;
use ItPack\DisenchantItCommand\Factory\ScopeConfigurationFactory;
use JsonSchema\Validator;
use Throwable;

final readonly class ApplicationFactory implements ApplicationFactoryInterface
{
    /** @param ?Closure(string): void $recorderHealth */
    public function __construct(
        private ?ExecutionRecorderInterface $recorder = null,
        private ?Closure $recorderHealth = null,
        private int $recorderLimit = DetectionDisenchanterFactory::DEFAULT_LIMIT,
    ) {
        if ($recorderLimit < 1 || $recorderLimit > DetectionDisenchanterFactory::MAX_LIMIT) {
            throw new InvalidArgumentException('Invalid recorder delivery limit.');
        }
    }

    public function build(): ApplicationInterface
    {
        $registry = new CommandRegistry();
        $registration = new Registration(
            new CommandDefinitionBuilder(),
            static fn (CommandName $name, Closure|UseCaseInterface $useCase): Handler => new Handler($name, $useCase),
        );
        $directory = $this->normalizedDirectory();
        try {
            $snapshot = $this->loadEnvironment();
        } catch (ReadException $readException) {
            $snapshot = $readException;
        }
        $environment = [];
        $resolver = $this->buildResolver($snapshot);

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

    private function loadEnvironment(): string
    {
        $reader = new EnvReader(['DISENCHANT_MIN_OCCURRENCES', 'DISENCHANT_VERIFY_SYNTAX']);
        foreach (new EnvSource()->discover() as $resource) {
            return $reader->read($resource);
        }

        throw new ReadException('Unable to read environment configuration.');
    }

    private function buildResolver(string|ReadException $snapshot): ConfigurationResolver
    {
        return new ConfigurationResolver(
            new ConfigurationJsonDecoder(
                new Validator(),
            ),
            new ConfigurationDocumentFactory(),
            new ConfigurationPipeline(),
            ConfigurationNetteSchema::create(),
            $snapshot,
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
            CommandName::Init => $this->buildInitUseCase($directory),
            CommandName::ConfigValidate,
            CommandName::ConfigExplain => $this->buildConfigUseCase($resolver, $directory, $environment),
            CommandName::Detect => $this->buildDetectUseCase($resolver, $directory, $environment),
            CommandName::Check,
            CommandName::Fix => $this->buildCheckFixUseCase($resolver, $directory, $environment),
        };
    }

    private function buildInitUseCase(string $directory): Closure
    {
        return static fn (RequestInterface $request): ResultInterface => new InitUseCase(
            new InitialConfigurationWriter(new DefaultStreamAccess()),
            $directory,
            new ResultFactory($request->format ?? OutputFormat::DEFAULT),
        )($request);
    }

    /**
     * @param array<string, string> $environment
     */
    private function buildConfigUseCase(
        ConfigurationResolverInterface $resolver,
        string $directory,
        array $environment,
    ): Closure {
        return function (RequestInterface $request) use ($resolver, $directory, $environment): ResultInterface {
            $cached = new RequestConfigurationResolver($resolver);
            $format = $request->format ?? OutputFormat::DEFAULT;
            $limit = ConsoleReportLimitInterface::DEFAULT_BYTES;
            $maxDiagnostics = ResultInterface::MAX_DIAGNOSTICS;
            if ($this->shouldResolveConfig($request)) {
                $this->applyResolvedConfig(
                    $cached,
                    $directory,
                    $environment,
                    $request,
                    $format,
                    $limit,
                    $maxDiagnostics,
                );
            }

            return new ConfigurationUseCase(
                $cached,
                $directory,
                new ResultFactory(
                    OutputFormat::isValid($format) ? $format : OutputFormat::DEFAULT,
                    $limit,
                    $maxDiagnostics,
                ),
                $environment,
            )($request);
        };
    }

    /**
     * @param array<string, string> $environment
     */
    private function buildDetectUseCase(
        ConfigurationResolverInterface $resolver,
        string $directory,
        array $environment,
    ): Closure {
        return function (RequestInterface $request) use ($resolver, $directory, $environment): ResultInterface {
            $cached = new RequestConfigurationResolver($resolver);
            $resolved = $this->resolveSourceFormatAndLimit($cached, $directory, $environment, $request);
            $resultFactory = new ResultFactory(
                $resolved['format'] ?? OutputFormat::DEFAULT,
                $resolved['limit'],
                $resolved['maxDiagnostics'],
            );

            try {
                return new DetectionUseCase(
                    $cached,
                    ProductionSourceDiscovery::factory(),
                    new SourceReader($directory),
                    $this->detectionFactory($resolved['maxRecorderEvents']),
                    $directory,
                    $directory,
                    $resultFactory,
                    new ScopeConfigurationFactory(),
                    $environment,
                    new SourceLimits(),
                )($request);
            } catch (Throwable) {
                return $this->internalFailure($request);
            }
        };
    }

    /**
     * @param array<string, string> $environment
     */
    private function buildCheckFixUseCase(
        ConfigurationResolverInterface $resolver,
        string $directory,
        array $environment,
    ): Closure {
        return function (RequestInterface $request) use ($resolver, $directory, $environment): ResultInterface {
            $cached = new RequestConfigurationResolver($resolver);
            $resolved = $this->resolveSourceFormatAndLimit($cached, $directory, $environment, $request);
            $resultFactory = new ResultFactory(
                $resolved['format'] ?? OutputFormat::DEFAULT,
                $resolved['limit'],
                $resolved['maxDiagnostics'],
            );

            try {
                $useCaseClass = $request->command === CommandName::Check
                    ? CheckUseCase::class
                    : FixUseCase::class;

                return new $useCaseClass(
                    $cached,
                    ProductionSourceDiscovery::factory(),
                    new SourceReader($directory),
                    $this->detectionFactory($resolved['maxRecorderEvents']),
                    $directory,
                    $directory,
                    $resultFactory,
                    new ScopeConfigurationFactory(),
                    $environment,
                    new SourceLimits(),
                    new PhpSyntaxVerifier(),
                )($request);
            } catch (Throwable) {
                return $this->internalFailure($request);
            }
        };
    }

    /**
     * @param array<string, string> $environment
     */
    private function applyResolvedConfig(
        RequestConfigurationResolver $cached,
        string $directory,
        array $environment,
        RequestInterface $request,
        ?string &$format,
        int &$limit,
        int &$maxDiagnostics,
    ): void {
        try {
            $resolved = $cached->resolve($directory, $request->config, $environment);
            $limit = $this->reportLimit($resolved);
            $maxDiagnostics = $this->diagnosticLimit($resolved);
            [, $format] = new ConfigurationOutput()->apply($resolved, $request->format);
        } catch (Throwable) {
            // The use case maps the same resolution or validation failure to a
            // diagnostic, so no independent reporting path remains here.
            // @runit-allow-empty-catch
        }
    }

    private function shouldResolveConfig(RequestInterface $request): bool
    {
        return $request->paths === null && $request->excludes === null && $request->dryRun === null;
    }

    /** @param array{values: array<string, mixed>, origins: array<string, string>} $resolved */
    private function reportLimit(array $resolved): int
    {
        return $this->limitForKey(
            $resolved,
            'maxReportBytes',
            ConsoleReportLimitInterface::MAX_BYTES,
            ConsoleReportLimitInterface::DEFAULT_BYTES,
        );
    }

    /** @param array{values: array<string, mixed>, origins: array<string, string>} $resolved */
    private function diagnosticLimit(array $resolved): int
    {
        return $this->limitForKey(
            $resolved,
            'maxDiagnostics',
            ResultInterface::MAX_DIAGNOSTICS,
            ResultInterface::MAX_DIAGNOSTICS,
        );
    }

    /** @param array{values: array<string, mixed>, origins: array<string, string>} $resolved */
    private function configuredRecorderLimit(array $resolved): int
    {
        $origin = $resolved['origins']['output.maxRecorderEvents'] ?? 'default';
        if ($origin === 'default') {
            return $this->recorderLimit;
        }

        return $this->limitForKey(
            $resolved,
            'maxRecorderEvents',
            DetectionDisenchanterFactory::MAX_LIMIT,
            $this->recorderLimit,
        );
    }

    /**
     * @param array{values: array<string, mixed>, origins: array<string, string>} $resolved
     */
    private function limitForKey(array $resolved, string $key, int $max, int $default): int
    {
        $output = $resolved['values']['output'] ?? null;
        if (!is_array($output)) {
            return $default;
        }
        return $this->validLimit($output[$key] ?? null, $max, $default);
    }

    private function validLimit(mixed $limit, int $max, int $default): int
    {
        if (!is_int($limit) || $limit < 1 || $limit > $max) {
            return $default;
        }
        return $limit;
    }

    private function detectionFactory(int $recorderLimit): DetectionDisenchanterFactory
    {
        return new DetectionDisenchanterFactory($this->recorder, $this->recorderHealth, $recorderLimit);
    }

    /**
     * @param array<string, string> $environment
     * @return array{format: ?string, limit: int, maxDiagnostics: int, maxRecorderEvents: int}
     */
    private function resolveSourceFormatAndLimit(
        RequestConfigurationResolver $cached,
        string $directory,
        array $environment,
        RequestInterface $request,
    ): array {
        $limit = ConsoleReportLimitInterface::DEFAULT_BYTES;
        $maxDiagnostics = ResultInterface::MAX_DIAGNOSTICS;
        $maxRecorderEvents = $this->recorderLimit;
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
            $maxDiagnostics = $this->diagnosticLimit($resolved);
            $maxRecorderEvents = $this->configuredRecorderLimit($resolved);
            $format = $request->command === CommandName::Detect
                ? $this->resolveDetectFormat($cached, $directory, $environment, $request)
                : $this->chooseDetectFormat(
                    $request,
                    new SourceConfigurationValidator()->validate($resolved['values'])['format'],
                );
        } catch (Throwable) {
            // The use case reports resolution failures.
            if ($request->command === CommandName::Detect) {
                $format = $this->resolveDetectFormat($cached, $directory, $environment, $request);
            }
        }

        return [
            'format' => $format,
            'limit' => $limit,
            'maxDiagnostics' => $maxDiagnostics,
            'maxRecorderEvents' => $maxRecorderEvents,
        ];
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
            $validated = new DetectionConfigurationValidator()->validate(
                $configuration['values'],
            );

            return $validated['format'];
        } catch (Throwable) {
            return null;
        }
    }
}
