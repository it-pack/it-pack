<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use InvalidArgumentException;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScope;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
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
use ItPack\DisenchantItCommand\ValueObject\RelativePathPolicy;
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
        private ResultFactoryInterface $resultFactory,
        private array $environment = [],
        private SourceLimits $limits = new SourceLimits(),
    ) {
    }

    public function __invoke(RequestInterface $request): ResultInterface
    {
        $this->validateRequest($request);
        $resolved = $this->resolveConfiguration($request);
        if ($resolved instanceof ResultInterface) {
            return $resolved;
        }
        [$configuration, $fqcn, $minimum, $maxFindings] = $resolved;
        $sources = $this->readSources($request, $configuration);
        if ($sources instanceof ResultInterface) {
            return $sources;
        }

        return $this->detect($sources, $fqcn, $minimum, $maxFindings);
    }

    private function validateRequest(RequestInterface $request): void
    {
        if ($request->command !== self::COMMAND) {
            throw new ValueError('Unsupported detection command.');
        }

        $outputFormat = $request->format ?? OutputFormat::DEFAULT;
        if (!OutputFormat::isValid($outputFormat)) {
            throw new InvalidArgumentException('Invalid output format.');
        }
    }

    /**
     * @return array{array{values: array<string, mixed>, origins: array<string, string>}, bool, int, int}|ResultInterface
     */
    private function resolveConfiguration(RequestInterface $request): array|ResultInterface
    {
        try {
            $configuration = $this->resolver->resolve(
                $this->directory,
                $request->config,
                $this->environment,
                $request->paths,
                $request->excludes,
            );
            [, $fqcn, $minimum] = new DetectionConfigurationValidator()->validate(
                $configuration['values'],
            );
            $maxFindings = $this->maxFindings($configuration['values']['output']);
            return [$configuration, $fqcn, $minimum, $maxFindings];
        } catch (InvalidArgumentException | ValueError) {
            return $this->failure(Status::Invalid, DiagnosticCode::ConfigInvalid);
        } catch (RuntimeException) {
            return $this->failure(Status::Failed, DiagnosticCode::ConfigRead);
        } catch (Throwable) {
            return $this->failure(Status::Failed, DiagnosticCode::Internal);
        }
    }

    private function maxFindings(mixed $output): int
    {
        if (!is_array($output)) {
            throw new InvalidArgumentException('Invalid configuration.');
        }
        $limit = array_key_exists('maxFindings', $output) ? $output['maxFindings'] : ResultInterface::MAX_FINDINGS;
        return $this->validateFindingLimit($limit);
    }

    private function validateFindingLimit(mixed $limit): int
    {
        if (!is_int($limit) || $limit < 1 || $limit > 10000) {
            throw new InvalidArgumentException('Invalid configuration.');
        }
        return $limit;
    }

    /**
     * @param array{values: array<string, mixed>, origins: array<string, string>} $configuration
     * @return array<string, array{content: string, fingerprint: string}>|ResultInterface
     */
    private function readSources(
        RequestInterface $request,
        array $configuration,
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
            return $this->failure(Status::Failed, DiagnosticCode::PathInvalid);
        } catch (DiscoveryEmptyException) {
            return $this->failure(Status::Failed, DiagnosticCode::DiscoveryEmpty);
        } catch (InputLimitException) {
            return $this->failure(Status::Failed, DiagnosticCode::InputLimit);
        } catch (Throwable) {
            return $this->failure(Status::Failed, DiagnosticCode::Internal);
        }
    }

    private function configDirectory(?string $configFile): string
    {
        return $configFile === null ? $this->directory : dirname(
            str_starts_with($configFile, '/') ? $configFile : $this->directory . '/' . $configFile,
        );
    }

    /** @param array<string, array{content: string, fingerprint: string}> $sources */
    private function detect(array $sources, bool $fqcn, int $minimum, int $maxFindings): ResultInterface
    {
        try {
            $scope = new DisenchantScope(convertFqcnToClassConst: $fqcn);
            $detector = $this->detectorFactory->buildWithScope($scope);
            if (!$this->validSourcePaths($sources)) {
                return $this->failure(Status::Failed, DiagnosticCode::PathInvalid);
            }
            $findings = new DetectionFindingProjector($maxFindings)->project($detector, $sources, $minimum);
            if ($findings instanceof DiagnosticCode) {
                return $this->failure(Status::Failed, $findings);
            }
            if ($findings === null) {
                return $this->failure(Status::Failed, DiagnosticCode::ReportLimit);
            }
        } catch (Throwable) {
            return $this->failure(Status::Failed, DiagnosticCode::Internal);
        }

        return $this->resultFactory->build(
            self::COMMAND,
            Status::Success,
            true,
            counts: ['files' => count($sources), 'findings' => count($findings)],
            findings: $findings,
        );
    }

    /** @param array<string, array{content: string, fingerprint: string}> $sources */
    private function validSourcePaths(array $sources): bool
    {
        return array_all(
            $sources,
            fn (array $_source, $path): bool => RelativePathPolicy::isValid($path),
        );
    }

    private function failure(Status $status, DiagnosticCode $code): ResultInterface
    {
        return $this->resultFactory->withDiagnosticCodes(
            self::COMMAND,
            $status,
            false,
            diagnostics: [$code],
        );
    }
}
