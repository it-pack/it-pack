<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use Closure;
use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScopeInterface;
use ItPack\DisenchantItCommand\Command\Report\Change;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\ResultFactoryInterface;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Report\VerificationStatus;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ScopeConfigurationFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ScopedDisenchanterFactoryInterface;
use ItPack\DisenchantItCommand\Contract\SourceLimits;
use ItPack\DisenchantItCommand\Contract\SourceReaderInterface;
use ItPack\DisenchantItCommand\Contract\SyntaxVerifierInterface;
use ItPack\DisenchantItCommand\Contract\VerificationException;
use ItPack\DisenchantItCommand\ValueObject\RelativePathPolicy;
use Throwable;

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
    use BaseUseCaseSupport;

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
        private ?SyntaxVerifierInterface $verifier = null,
        private ?Closure $interrupt = null,
    ) {
    }

    protected function getConfigurationValidator(): ConfigurationValidatorInterface
    {
        return new SourceConfigurationValidator();
    }

    /**
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @return array{changes: list<Change>, files: int, proposed: array<string, string>}|ResultInterface
     */
    private function planSources(array $sources, DisenchantScopeInterface $scope, int $minimum): array|ResultInterface
    {
        try {
            $disenchanter = $this->detectorFactory->buildWithScope($scope);
            $changes = [];
            /** @var array<string, string> $proposed */
            $proposed = [];
            $files = 0;
            ksort($sources, SORT_STRING);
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
     * Enforce the report change limit before any source is mutated, so a plan that
     * cannot be reported never partially rewrites the tree.
     *
     * @param array{changes: list<Change>, files: int, proposed: array<string, string>} $planned
     */
    private function exceedsChangeLimit(array $planned): bool
    {
        return count($planned['changes']) > ResultInterface::MAX_CHANGES;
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

    private function validSourcePath(string $path): bool
    {
        return RelativePathPolicy::isValid($path);
    }

    /**
     * Cooperative interruption seam. Returns true when an injected predicate asks
     * the apply loop to stop; the default composition never interrupts.
     */
    private function interrupted(): bool
    {
        $interrupt = $this->interrupt;
        if (!$interrupt instanceof Closure) {
            return false;
        }

        return $interrupt() === true;
    }

    /**
     * Lint every proposed output without executing it. Returns the verification
     * status, or a failure result when verification is requested but impossible or
     * a subprocess/infrastructure error occurs.
     *
     * @param array<string, string> $proposed
     */
    private function verifyProposed(array $proposed, bool $verifySyntax): VerificationStatus|ResultInterface
    {
        if (!$this->verifier instanceof SyntaxVerifierInterface) {
            if ($verifySyntax) {
                return $this->failure(Status::Failed, DiagnosticCode::Internal);
            }
            return VerificationStatus::NotAttempted;
        }
        try {
            return $this->lintProposed($proposed, $this->verifier);
        } catch (VerificationException) {
            return $this->failure(
                Status::Failed,
                DiagnosticCode::VerifyFailed,
                VerificationStatus::Failed,
            );
        } catch (Throwable) {
            return $this->failure(Status::Failed, DiagnosticCode::Internal);
        }
    }

    /**
     * @param array<string, string> $proposed
     */
    private function lintProposed(array $proposed, SyntaxVerifierInterface $verifier): VerificationStatus
    {
        if (array_any($proposed, fn (string $content): bool => !$verifier->isSyntaxValid($content))) {
            return VerificationStatus::Failed;
        }

        return VerificationStatus::Passed;
    }

    /**
     * Build a failure result with optional verification status and format.
     * Supports calls with:
     * - failure(Status, DiagnosticCode)
     * - failure(Status, DiagnosticCode, VerificationStatus)
     * - failure(Status, DiagnosticCode, string $format)
     * - failure(Status, DiagnosticCode, string $format, VerificationStatus)
     */
    private function failure(
        Status $status,
        DiagnosticCode $code,
        mixed $third = null,
        mixed $fourth = null,
    ): ResultInterface {
        $format = null;
        $verification = VerificationStatus::NotAttempted;

        if ($third instanceof VerificationStatus) {
            $verification = $third;
        } elseif (is_string($third)) {
            $format = $third;
            if ($fourth instanceof VerificationStatus) {
                $verification = $fourth;
            }
        } elseif ($fourth instanceof VerificationStatus) {
            $verification = $fourth;
        }

        return $this->resultFactory->withDiagnosticCodes(
            self::COMMAND,
            $status,
            false,
            diagnostics: [$code],
            verification: $verification,
            format: $format,
        );
    }
}
