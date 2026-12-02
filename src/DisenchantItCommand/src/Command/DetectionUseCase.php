<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

use InvalidArgumentException;
use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScope;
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
        if ($request->command !== self::COMMAND) {
            throw new ValueError('Unsupported detection command.');
        }

        $outputFormat = $request->format ?? 'text';
        if (!OutputFormat::isValid($outputFormat)) {
            throw new InvalidArgumentException('Invalid output format.');
        }
        try {
            $configuration = $this->resolver->resolve(
                $this->directory,
                $request->config,
                $this->environment,
                $request->paths,
                $request->excludes,
            );
            [$configFormat, $fqcn, $minimum] = $this->validateConfiguration($configuration['values']);
            $outputFormat = $request->format ?? $configFormat ?? 'text';
        } catch (InvalidArgumentException | ValueError) {
            return $this->failure(Status::Invalid, DiagnosticCode::ConfigInvalid, $outputFormat);
        } catch (RuntimeException) {
            return $this->failure(Status::Failed, DiagnosticCode::ConfigRead, $outputFormat);
        } catch (Throwable) {
            return $this->failure(Status::Failed, DiagnosticCode::Internal, $outputFormat);
        }

        try {
            $configFile = $request->config;
            $configDirectory = $configFile === null ? $this->directory : dirname(
                str_starts_with($configFile, '/') ? $configFile : $this->directory . '/' . $configFile,
            );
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
            $sources = $this->reader->read($paths, $this->limits->maxFileBytes, $this->limits->maxTotalBytes);
        } catch (PathException) {
            return $this->failure(Status::Failed, DiagnosticCode::PathInvalid, $outputFormat);
        } catch (DiscoveryEmptyException) {
            return $this->failure(Status::Failed, DiagnosticCode::DiscoveryEmpty, $outputFormat);
        } catch (InputLimitException) {
            return $this->failure(Status::Failed, DiagnosticCode::InputLimit, $outputFormat);
        } catch (Throwable) {
            return $this->failure(Status::Failed, DiagnosticCode::Internal, $outputFormat);
        }

        try {
            $scope = new DisenchantScope(convertFqcnToClassConst: $fqcn);
            $detector = $this->detectorFactory->buildWithScope($scope);
        } catch (Throwable) {
            return $this->failure(Status::Failed, DiagnosticCode::Internal, $outputFormat);
        }

        try {
            $findings = $this->projectFindings($detector, $sources, $minimum);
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

    /** @param array<string, mixed> $values
     *  @return array{?string, bool, int}
     */
    private function validateConfiguration(array $values): array
    {
        $output = $values['output'] ?? null;
        $promotion = $values['promotion'] ?? null;
        $verification = $values['verification'] ?? null;
        $semconv = $values['semconv'] ?? null;
        $minimum = $values['minOccurrences'] ?? null;
        $format = is_array($output) ? ($output['format'] ?? null) : null;
        if ($format !== null && !OutputFormat::isValid($format)) {
            throw new InvalidArgumentException('Invalid output format.');
        }
        if (!is_array($output) || !is_array($promotion) || !is_array($verification) || !is_array($semconv)
            || !is_int($minimum) || $minimum < 1 || !is_bool($promotion['fqcn'] ?? null)
            || ($output['includeSourceDetails'] ?? null) !== false
            || ($verification['syntax'] ?? null) !== false || ($semconv['enabled'] ?? null) !== false) {
            throw new InvalidArgumentException('Unsupported detection configuration.');
        }

        return [$format, $promotion['fqcn'], $minimum];
    }

    /**
     * @param array<string, array{content: string, fingerprint: string}> $sources
     * @return list<Finding>|null
     */
    private function projectFindings(DisenchanterInterface $detector, array $sources, int $minimum): ?array
    {
        $findings = [];
        foreach ($sources as $path => $source) {
            foreach ($detector->detect($source['content'], $path) as $candidate) {
                if ($candidate->count() < $minimum) {
                    continue;
                }
                foreach ($candidate->occurrences as $literal) {
                    if (count($findings) >= Result::MAX_FINDINGS) {
                        return null;
                    }
                    $findings[] = new Finding($path, $literal->line, $literal->role->value);
                }
            }
        }

        return $findings;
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
