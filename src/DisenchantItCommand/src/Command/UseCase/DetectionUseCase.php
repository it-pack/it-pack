<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use InvalidArgumentException;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScopeInterface;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\ResultFactoryInterface;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ScopeConfigurationFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ScopedDisenchanterFactoryInterface;
use ItPack\DisenchantItCommand\Contract\SourceLimits;
use ItPack\DisenchantItCommand\Contract\SourceReaderInterface;
use ItPack\DisenchantItCommand\ValueObject\RelativePathPolicy;
use Throwable;
use ValueError;

final class DetectionUseCase implements UseCaseInterface
{
    use BaseUseCaseSupport;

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
        private ScopeConfigurationFactoryInterface $scopeConfigurationFactory,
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
        [$configuration, $scope, $minimum, $maxFindings] = $resolved;
        $sources = $this->readSources($request, $configuration);
        if ($sources instanceof ResultInterface) {
            return $sources;
        }

        assert(is_int($maxFindings));

        return $this->detect($sources, $scope, $minimum, $maxFindings);
    }

    protected function getConfigurationValidator(): DetectionConfigurationValidator
    {
        return new DetectionConfigurationValidator();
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
     * @param array<string, array{content: string, fingerprint: string}> $sources
     */
    private function detect(
        array $sources,
        DisenchantScopeInterface $scope,
        int $minimum,
        int $maxFindings,
    ): ResultInterface {
        try {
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
}
