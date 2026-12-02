<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use InvalidArgumentException;
use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScope;
use ItPack\DisenchantItCommand\Command\Report\Change;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\ResultFactoryInterface;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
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

/**
 * Shared read-and-plan pipeline for the source use cases (check, fix).
 *
 * Holds the injected collaborators and the identical configuration-resolution,
 * discovery, and source-reading steps so the concrete use cases only differ in
 * their command constant and their plan/apply step. The host class must define a
 * `private const CommandName COMMAND` used for diagnostics and results.
 */
trait SourceUseCaseSupport
{
    /** @param array<string, string> $environment */
    public function __construct(
        private readonly ConfigurationResolverInterface $resolver,
        private readonly ResolvedSourceDiscoveryFactoryInterface $discoveryFactory,
        private readonly SourceReaderInterface $reader,
        private readonly ScopedDisenchanterFactoryInterface $detectorFactory,
        private readonly string $root,
        private readonly string $directory,
        private readonly ResultFactoryInterface $resultFactory,
        private readonly array $environment = [],
        private readonly SourceLimits $limits = new SourceLimits(),
    ) {
    }

    /**
     * @return array{array{values: array<string, mixed>, origins: array<string, string>}, bool, int}|ResultInterface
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
            return [$configuration, $fqcn, $minimum];
        } catch (InvalidArgumentException | ValueError) {
            return $this->failure(Status::Invalid, DiagnosticCode::ConfigInvalid);
        } catch (RuntimeException) {
            return $this->failure(Status::Failed, DiagnosticCode::ConfigRead);
        } catch (Throwable) {
            return $this->failure(Status::Failed, DiagnosticCode::Internal);
        }
    }

    /**
     * @param array{values: array<string, mixed>, origins: array<string, string>} $configuration
     * @return array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}>|ResultInterface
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

    /**
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @return array{changes: list<Change>, files: int, proposed: array<string, string>}|ResultInterface
     */
    private function planSources(array $sources, bool $fqcn, int $minimum): array|ResultInterface
    {
        try {
            $scope = new DisenchantScope(convertFqcnToClassConst: $fqcn);
            $disenchanter = $this->detectorFactory->buildWithScope($scope);
            $changes = [];
            /** @var array<string, string> $proposed */
            $proposed = [];
            $files = 0;
            foreach ($sources as $relativePath => $source) {
                $rewritten = $this->rewriteSource($relativePath, $source, $minimum, $disenchanter);
                if ($rewritten instanceof ResultInterface) {
                    return $rewritten;
                }
                $files++;
                if ($rewritten[0] === $source['content']) {
                    continue;
                }
                $changes[] = new Change($relativePath, 'rewrite');
                $proposed[$relativePath] = $rewritten[0];
            }

            return ['changes' => $changes, 'files' => $files, 'proposed' => $proposed];
        } catch (Throwable) {
            return $this->failure(Status::Failed, DiagnosticCode::PlanFailed);
        }
    }

    /**
     * @param array{content: string} $source
     * @return array{0: string}|ResultInterface
     */
    private function rewriteSource(
        string $relativePath,
        array $source,
        int $minimum,
        DisenchanterInterface $disenchanter,
    ): array|ResultInterface {
        if (!$this->validSourcePath($relativePath)) {
            return $this->failure(Status::Failed, DiagnosticCode::PathInvalid);
        }
        try {
            return [$disenchanter->rewrite($source['content'], $minimum, $relativePath)];
        } catch (Throwable) {
            return $this->failure(Status::Failed, DiagnosticCode::ParseFailed);
        }
    }

    private function configDirectory(?string $configFile): string
    {
        return $configFile === null ? $this->directory : dirname(
            str_starts_with($configFile, '/') ? $configFile : $this->directory . '/' . $configFile,
        );
    }

    private function validSourcePath(string $path): bool
    {
        return RelativePathPolicy::isValid($path);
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
