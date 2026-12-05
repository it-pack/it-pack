<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use InvalidArgumentException;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScopeInterface;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use ItPack\DisenchantItCommand\Contract\DiscoveryEmptyException;
use ItPack\DisenchantItCommand\Contract\InputLimitException;
use ItPack\DisenchantItCommand\Contract\PathException;
use ItPack\DisenchantItCommand\Contract\ScopeConfigurationFactoryInterface;
use RuntimeException;
use Throwable;
use ValueError;

/**
 * Base trait for use cases that resolve configuration, discover and read sources.
 * The host class must define the following promoted properties:
 * - ConfigurationResolverInterface $resolver
 * - ResolvedSourceDiscoveryFactoryInterface $discoveryFactory
 * - SourceReaderInterface $reader
 * - ScopedDisenchanterFactoryInterface $detectorFactory
 * - string $root
 * - string $directory
 * - ResultFactoryInterface $resultFactory
 * - array $environment = []
 * - SourceLimits $limits
 * - ScopeConfigurationFactoryInterface $scopeConfigurationFactory
 * And a private const CommandName COMMAND.
 */
trait BaseUseCaseSupport
{
    /**
     * @return array{array{values: array<string, mixed>, origins: array<string, string>}, DisenchantScopeInterface, int, mixed}|ResultInterface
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
            $validator = $this->getConfigurationValidator();
            $validated = $validator->validate($configuration['values']);
            $scopeConfig = $this->scopeConfigurationFactory->create(
                $validated['scope'],
                $validated['fqcn'],
            );
            return [$configuration, $scopeConfig, $validated['minimum'], $validated['extra']];
        } catch (InvalidArgumentException | ValueError) {
            return $this->failure(Status::Invalid, DiagnosticCode::ConfigInvalid, $request->format);
        } catch (RuntimeException) {
            return $this->failure(Status::Failed, DiagnosticCode::ConfigRead, $request->format);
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
        $format = $this->resolveFormat($request, $configuration);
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
            return $this->failure(Status::Failed, DiagnosticCode::PathInvalid, $format);
        } catch (DiscoveryEmptyException) {
            return $this->failure(Status::Failed, DiagnosticCode::DiscoveryEmpty, $format);
        } catch (InputLimitException) {
            return $this->failure(Status::Failed, DiagnosticCode::InputLimit, $format);
        } catch (Throwable) {
            return $this->failure(Status::Failed, DiagnosticCode::Internal, $format);
        }
    }

    /**
     * Resolve the output format for a failure result, preferring the CLI override
     * and falling back to the resolved configuration's output format.
     *
     * @param array{values: array<string, mixed>, origins: array<string, string>} $configuration
     */
    private function resolveFormat(RequestInterface $request, array $configuration): ?string
    {
        if ($request->format !== null) {
            return $request->format;
        }

        return $this->extractFormat($configuration);
    }

    /**
     * @param array{values: array<string, mixed>, origins: array<string, string>} $configuration
     */
    private function extractFormat(array $configuration): ?string
    {
        $output = $configuration['values']['output'] ?? null;
        if (!is_array($output)) {
            return null;
        }
        $format = $output['format'] ?? null;
        return is_string($format) ? $format : null;
    }

    private function configDirectory(?string $configFile): string
    {
        return $configFile === null ? $this->directory : dirname(
            str_starts_with($configFile, '/') ? $configFile : $this->directory . '/' . $configFile,
        );
    }

    /**
     * Returns the validator instance for this use case's configuration.
     * Must return an object implementing ConfigurationValidatorInterface.
     */
    abstract protected function getConfigurationValidator(): ConfigurationValidatorInterface;

    /**
     * Build a failure result. Override in concrete use cases if additional parameters needed.
     */
    protected function failure(
        Status $status,
        DiagnosticCode $code,
        ?string $format = null,
    ): ResultInterface {
        return $this->resultFactory->withDiagnosticCodes(
            self::COMMAND,
            $status,
            false,
            diagnostics: [$code],
            format: $format,
        );
    }
}
