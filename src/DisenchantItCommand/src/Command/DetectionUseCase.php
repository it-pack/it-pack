<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

use InvalidArgumentException;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScope;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ScopedDisenchanterFactoryInterface;
use ItPack\DisenchantItCommand\Contract\SourceReaderInterface;
use Throwable;
use ValueError;

final readonly class DetectionUseCase implements UseCaseInterface
{
    /** @param array<string, string> $environment */
    public function __construct(
        private ConfigurationResolverInterface $resolver,
        private ResolvedSourceDiscoveryFactoryInterface $discoveryFactory,
        private SourceReaderInterface $reader,
        private ScopedDisenchanterFactoryInterface $detectorFactory,
        private string $root,
        private string $directory,
        private array $environment = [],
    ) {
    }

    public function __invoke(RequestInterface $request): Result
    {
        if ($request->command !== CommandName::Detect) {
            throw new ValueError('Unsupported detection command.');
        }

        $format = $request->format ?? 'json';
        try {
            $configuration = $this->resolver->resolve(
                $this->directory,
                $request->config,
                $this->environment,
                $request->paths,
                $request->excludes,
            );
            $values = $configuration['values'];
            $output = $values['output'] ?? null;
            $promotion = $values['promotion'] ?? null;
            $verification = $values['verification'] ?? null;
            $semconv = $values['semconv'] ?? null;
            $minimum = $values['minOccurrences'] ?? null;
            if (!is_array($output) || !is_array($promotion) || !is_array($verification) || !is_array($semconv)
                || !is_int($minimum) || $minimum < 1 || !is_bool($promotion['fqcn'] ?? null)
                || ($output['includeSourceDetails'] ?? null) !== false
                || ($verification['syntax'] ?? null) !== false || ($semconv['enabled'] ?? null) !== false) {
                throw new InvalidArgumentException('Unsupported detection configuration.');
            }
            $format = $request->format ?? ($output['format'] ?? null);
            if (!in_array($format, ['text', 'json'], true)) {
                throw new InvalidArgumentException('Invalid output format.');
            }
        } catch (InvalidArgumentException | ValueError) {
            return $this->failure(Status::Invalid, DiagnosticCode::ConfigInvalid, $request->format ?? 'json');
        } catch (Throwable) {
            return $this->failure(Status::Failed, DiagnosticCode::ConfigRead, $request->format ?? 'json');
        }

        try {
            $configFile = $request->config;
            $configDirectory = $configFile === null ? $this->directory : dirname(
                str_starts_with($configFile, '/') ? $configFile : $this->directory . '/' . $configFile,
            );
            $paths = $this->discoveryFactory->build($this->root)->discover(
                $configuration,
                $this->root,
                $this->directory,
                $configDirectory,
            );
            $sources = $this->reader->read($paths, 1000000, 104857600);
        } catch (Throwable) {
            return $this->failure(Status::Failed, DiagnosticCode::PathInvalid, $format);
        }

        try {
            $scope = new DisenchantScope(convertFqcnToClassConst: $promotion['fqcn']);
            $detector = $this->detectorFactory->buildWithScope($scope);
        } catch (Throwable) {
            return $this->failure(Status::Failed, DiagnosticCode::Internal, $format);
        }

        $findings = [];
        try {
            foreach ($sources as $path => $source) {
                foreach ($detector->detect($source['content'], $path) as $candidate) {
                    if ($candidate->count() < $minimum) {
                        continue;
                    }
                    foreach ($candidate->occurrences as $literal) {
                        if (count($findings) >= 10000) {
                            return $this->failure(Status::Failed, DiagnosticCode::ReportLimit, $format);
                        }
                        $findings[] = new Finding($path, $literal->line, $literal->role->value);
                    }
                }
            }
        } catch (Throwable $e) {
            $code = $e instanceof InvalidArgumentException ? DiagnosticCode::PathInvalid : DiagnosticCode::ParseFailed;
            return $this->failure(Status::Failed, $code, $format);
        }

        return new Result(
            CommandName::Detect,
            Status::Success,
            true,
            counts: ['files' => count($sources), 'findings' => count($findings)],
            findings: $findings,
            outputFormat: $format,
        );
    }

    private function failure(Status $status, DiagnosticCode $code, string $format): Result
    {
        return new Result(CommandName::Detect, $status, false, diagnostics: [new Diagnostic($code)], outputFormat: $format);
    }
}
