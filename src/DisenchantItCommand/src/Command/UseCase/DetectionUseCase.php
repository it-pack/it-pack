<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use InvalidArgumentException;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScope;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\ResultFactory;
use ItPack\DisenchantItCommand\Command\Report\ResultFactoryInterface;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use ItPack\DisenchantItCommand\Contract\DiscoveryEmptyException;
use ItPack\DisenchantItCommand\Contract\InputLimitException;
use ItPack\DisenchantItCommand\Contract\PathException;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ScopedDisenchanterFactoryInterface;
use ItPack\DisenchantItCommand\Contract\SourceLimits;
use ItPack\DisenchantItCommand\Contract\SourceReaderInterface;
use RuntimeException;
use Throwable;
use ValueError;

final readonly class DetectionUseCase implements UseCaseInterface
{
    private const CommandName COMMAND = CommandName::Detect;

    /** @param array<string, string> $environment */
    public function __construct(
        private ConfigurationResolverInterface $resolver,
        private ResolvedSourceDiscoveryFactoryInterface $discoveryFactory,
        private SourceReaderInterface $reader,
        private ScopedDisenchanterFactoryInterface $detectorFactory,
        private string $root,
        private string $directory,
        private array $environment = [],
        private SourceLimits $limits = new SourceLimits(),
        private ResultFactoryInterface $resultFactory = new ResultFactory(),
    ) {
    }

    public function __invoke(RequestInterface $request): ResultInterface
    {
        $outputFormat = $this->requestFormat($request);
        $resolved = $this->resolveConfiguration($request, $outputFormat);
        if ($resolved instanceof ResultInterface) {
            return $resolved;
        }
        [$configuration, $fqcn, $minimum, $outputFormat] = $resolved;
        $sources = $this->readSources($request, $configuration, $outputFormat);
        if ($sources instanceof ResultInterface) {
            return $sources;
        }

        return $this->detect($sources, $fqcn, $minimum, $outputFormat);
    }

    private function requestFormat(RequestInterface $request): string
    {
        if ($request->command !== self::COMMAND) {
            throw new ValueError('Unsupported detection command.');
        }

        $outputFormat = $request->format ?? OutputFormat::DEFAULT;
        if (!OutputFormat::isValid($outputFormat)) {
            throw new InvalidArgumentException('Invalid output format.');
        }
        return $outputFormat;
    }

    /**
     * @return array{array{values: array<string, mixed>, origins: array<string, string>}, bool, int, string}|ResultInterface
     */
    private function resolveConfiguration(RequestInterface $request, string $outputFormat): array|ResultInterface
    {
        try {
            $configuration = $this->resolver->resolve(
                $this->directory,
                $request->config,
                $this->environment,
                $request->paths,
                $request->excludes,
            );
            [$configFormat, $fqcn, $minimum] = new DetectionConfigurationValidator()->validate(
                $configuration['values'],
            );
            $outputFormat = $this->resolvedFormat($request->format, $configFormat);
            return [$configuration, $fqcn, $minimum, $outputFormat];
        } catch (InvalidArgumentException | ValueError) {
            return $this->failure(Status::Invalid, DiagnosticCode::ConfigInvalid, $outputFormat);
        } catch (RuntimeException) {
            return $this->failure(Status::Failed, DiagnosticCode::ConfigRead, $outputFormat);
        } catch (Throwable) {
            return $this->failure(Status::Failed, DiagnosticCode::Internal, $outputFormat);
        }
    }

    private function resolvedFormat(?string $requestFormat, ?string $configFormat): string
    {
        return $requestFormat ?? $configFormat ?? OutputFormat::DEFAULT;
    }

    /**
     * @param array{values: array<string, mixed>, origins: array<string, string>} $configuration
     * @return array<string, array{content: string, fingerprint: string}>|ResultInterface
     */
    private function readSources(
        RequestInterface $request,
        array $configuration,
        string $outputFormat,
    ): array|ResultInterface {
        try {
            $configDirectory = $this->configDirectory($request->config);
            $paths = $this->discoveryFactory->build(
                $this->root,
                $this->limits->maxFiles,
                $this->limits->maxFileBytes,
                $this->limits->maxTotalBytes,
                $this->limits->maxEntries,
            )->discover(
                $configuration,
                $this->root,
                $this->directory,
                $configDirectory,
            );
            return $this->reader->read($paths, $this->limits->maxFileBytes, $this->limits->maxTotalBytes);
        } catch (PathException) {
            return $this->failure(Status::Failed, DiagnosticCode::PathInvalid, $outputFormat);
        } catch (DiscoveryEmptyException) {
            return $this->failure(Status::Failed, DiagnosticCode::DiscoveryEmpty, $outputFormat);
        } catch (InputLimitException) {
            return $this->failure(Status::Failed, DiagnosticCode::InputLimit, $outputFormat);
        } catch (Throwable) {
            return $this->failure(Status::Failed, DiagnosticCode::Internal, $outputFormat);
        }
    }

    private function configDirectory(?string $configFile): string
    {
        return $configFile === null ? $this->directory : dirname(
            str_starts_with($configFile, '/') ? $configFile : $this->directory . '/' . $configFile,
        );
    }

    /** @param array<string, array{content: string, fingerprint: string}> $sources */
    private function detect(array $sources, bool $fqcn, int $minimum, string $outputFormat): ResultInterface
    {
        try {
            $scope = new DisenchantScope(convertFqcnToClassConst: $fqcn);
            $detector = $this->detectorFactory->buildWithScope($scope);
        } catch (Throwable) {
            return $this->failure(Status::Failed, DiagnosticCode::Internal, $outputFormat);
        }

        try {
            $findings = new DetectionFindingProjector()->project($detector, $sources, $minimum);
            if ($findings === null) {
                return $this->failure(Status::Failed, DiagnosticCode::ReportLimit, $outputFormat);
            }
        } catch (Throwable $throwable) {
            $code = $throwable instanceof InvalidArgumentException
                ? DiagnosticCode::PathInvalid
                : DiagnosticCode::ParseFailed;
            return $this->failure(Status::Failed, $code, $outputFormat);
        }

        return $this->resultFactory->build(
            self::COMMAND,
            Status::Success,
            true,
            counts: ['files' => count($sources), 'findings' => count($findings)],
            findings: $findings,
            outputFormat: $outputFormat,
        );
    }

    private function failure(Status $status, DiagnosticCode $code, string $outputFormat): ResultInterface
    {
        return $this->resultFactory->withDiagnosticCodes(
            self::COMMAND,
            $status,
            false,
            diagnostics: [$code],
            outputFormat: $outputFormat,
        );
    }
}
