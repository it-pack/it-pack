<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use Closure;
use InvalidArgumentException;
use ItPack\DisenchantIt\Adapter\Inventory\ProjectSymbolInventory;
use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantIt\Exception\ConstantNameCollisionException;
use ItPack\DisenchantIt\Exception\MixedConstantGroupException;
use ItPack\DisenchantIt\Exception\ParseFailureException;
use ItPack\DisenchantIt\Exception\TypeNameCollisionException;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScopeInterface;
use ItPack\DisenchantItCommand\Command\Report\Change;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\ResultFactoryInterface;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Report\VerificationStatus;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use ItPack\DisenchantItCommand\Contract\InputLimitException;
use ItPack\DisenchantItCommand\Contract\NamingDisenchanterFactoryInterface;
use ItPack\DisenchantItCommand\Contract\PromotionDisenchanterFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ScopeConfigurationFactoryInterface;
use ItPack\DisenchantItCommand\Contract\ScopedDisenchanterFactoryInterface;
use ItPack\DisenchantItCommand\Contract\SourceLimits;
use ItPack\DisenchantItCommand\Contract\SourceReaderInterface;
use ItPack\DisenchantItCommand\Contract\SyntaxVerifierInterface;
use ItPack\DisenchantItCommand\Contract\VerificationException;
use ItPack\DisenchantItCommand\ValueObject\RelativePathPolicy;
use RuntimeException;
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

    /** @var array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}>|null */
    private ?array $inventorySnapshots = null;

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
     * Execute the planning with proper error handling.
     *
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     * @param array<string, mixed> $values
     * @return array{changes: list<Change>, files: int, proposed: array<string, string>}|ResultInterface
     */
    private function executePlanning(
        array $sources,
        DisenchantScopeInterface $scope,
        int $minimum,
        ?array $registry,
        array $values,
    ): array|ResultInterface {
        $naming = array_key_exists('naming', $values) || array_key_exists('dictionary', $values);
        $needsInventory = $naming || $registry !== null;
        $disenchanter = $this->buildConfiguredDisenchanter($scope, $values, $naming);
        $inventory = $needsInventory ? $this->createInventory() : null;
        $snapshot = $this->inventorySourceContents($needsInventory, $sources);
        $inventory?->validate($snapshot);
        $planned = $this->planSourcesWithDisenchanter(
            $sources,
            $minimum,
            $registry,
            $disenchanter,
        );
        $this->validateRegistryChanges($naming, $registry, $planned);
        $this->validatePlannedInventory($inventory, $snapshot, $planned);
        return $planned;
    }

    /** @param array{path: string}|null $registry
     *  @param array{changes: list<Change>, files: int, proposed: array<string, string>}|ResultInterface $planned
     */
    private function validateRegistryChanges(
        bool $naming,
        ?array $registry,
        array|ResultInterface $planned,
    ): void {
        if ($naming && $registry !== null && is_array($planned) && isset($planned['proposed'][$registry['path']])) {
            throw new InvalidArgumentException('Naming requires an unchanged SemConv registry.');
        }
    }

    /**
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     * @param array<string, mixed> $values
     * @return array{changes: list<Change>, files: int, proposed: array<string, string>}|ResultInterface
     */
    private function planSources(
        array $sources,
        DisenchantScopeInterface $scope,
        int $minimum,
        ?array $registry,
        array $values,
    ): array|ResultInterface {
        $this->inventorySnapshots = null;
        try {
            return $this->executePlanning($sources, $scope, $minimum, $registry, $values);
        } catch (ConstantNameCollisionException | MixedConstantGroupException | TypeNameCollisionException) {
            return $this->failure(Status::Failed, DiagnosticCode::NameCollision);
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
            if (array_any(
                ['constant collision', 'Duplicate constant', 'Duplicate enum member'],
                static fn (string $term): bool => str_contains($message, $term),
            )) {
                return $this->failure(Status::Failed, DiagnosticCode::NameCollision);
            }
            return $this->failure(Status::Failed, DiagnosticCode::PlanFailed);
        } catch (Throwable) {
            return $this->failure(Status::Failed, DiagnosticCode::PlanFailed);
        }
    }

    private function createInventory(): ProjectSymbolInventory
    {
        if (!class_exists(ProjectSymbolInventory::class)) {
            throw new InvalidArgumentException('Naming/dictionary need SDK ProjectSymbolInventory. Upgrade SDK.');
        }
        return new ProjectSymbolInventory();
    }

    /** @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     *  @return array<string, string>
     */
    private function inventorySourceContents(bool $naming, array $sources): array
    {
        return $naming ? $this->rootInventorySnapshot($sources) : [];
    }

    /** @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     *  @return array<string, string>
     */
    private function rootInventorySnapshot(array $sources): array
    {
        $discovery = $this->discoveryFactory->build(
            $this->root,
            $this->limits->maxFiles,
            $this->limits->maxFileBytes,
            $this->limits->maxTotalBytes,
            $this->limits->maxEntries,
        );
        $paths = $discovery->discover(
            ['values' => ['paths' => [$this->root], 'exclude' => [], 'semconv' => ['path' => null]], 'origins' => []],
            $this->root,
            $this->root,
            $this->root,
        );
        $snapshot = $this->reader->read($paths, $this->limits->maxFileBytes, $this->limits->maxTotalBytes);
        foreach ($sources as $path => $source) {
            if (!isset($snapshot[$path]) || $snapshot[$path] !== $source) {
                throw new InvalidArgumentException('Selected source differs from root inventory.');
            }
        }
        $this->inventorySnapshots = $snapshot;
        return array_map(static fn (array $source): string => $source['content'], $snapshot);
    }

    private function inventorySourcesUnchanged(): bool
    {
        // If no inventory snapshots were taken (no naming/semconv), the check passes
        if ($this->inventorySnapshots === null) {
            return true;
        }
        try {
            // Rerun bounded root discovery and compare discovered path set with inventorySnapshots
            $discovery = $this->discoveryFactory->build(
                $this->root,
                $this->limits->maxFiles,
                $this->limits->maxFileBytes,
                $this->limits->maxTotalBytes,
                $this->limits->maxEntries,
            );
            $paths = $discovery->discover(
                [
                    'values' => ['paths' => [$this->root], 'exclude' => [], 'semconv' => ['path' => null]],
                    'origins' => [],
                ],
                $this->root,
                $this->root,
                $this->root,
            );
            $snapshotPaths = array_keys($this->inventorySnapshots);
            sort($paths);
            sort($snapshotPaths);
            if ($paths !== $snapshotPaths) {
                return false;
            }
            // Verify saved snapshots with assertUnchanged
            foreach ($this->inventorySnapshots as $path => $snapshot) {
                $this->reader->assertUnchanged($path, $snapshot, $this->limits->maxFileBytes);
            }
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** @param array<string, string> $snapshot
     *  @param array{changes: list<Change>, files: int, proposed: array<string, string>}|ResultInterface $planned
     */
    private function validatePlannedInventory(
        ?ProjectSymbolInventory $inventory,
        array $snapshot,
        array|ResultInterface $planned,
    ): void {
        if ($inventory instanceof ProjectSymbolInventory && is_array($planned)) {
            $proposed = array_replace($snapshot, $planned['proposed']);
            $inventory->validateChanges($snapshot, $proposed);
        }
    }

    /** @param array<string, mixed> $values
     */
    private function buildConfiguredDisenchanter(
        DisenchantScopeInterface $scope,
        array $values,
        bool $naming,
    ): DisenchanterInterface {
        if (!$naming) {
            return $this->buildForPromotion($scope, $this->configuredPromotion($values));
        }
        if (!$this->detectorFactory instanceof NamingDisenchanterFactoryInterface) {
            throw new InvalidArgumentException('Unsupported naming configuration.');
        }
        return $this->detectorFactory->buildWithNaming($scope, $values);
    }

    /** @param array<string, mixed> $values
     *  @return array<mixed>
     */
    private function configuredPromotion(array $values): array
    {
        $promotion = $values['promotion'] ?? [];
        return is_array($promotion) ? $promotion : [];
    }

    /**
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     * @return array{changes: list<Change>, files: int, proposed: array<string, string>}|ResultInterface
     */
    private function planSourcesWithDisenchanter(
        array $sources,
        int $minimum,
        ?array $registry,
        DisenchanterInterface $disenchanter,
    ): array|ResultInterface {
        $changes = [];
        /** @var array<string, string> $proposed */
        $proposed = [];
        $files = 0;
        $registrySource = $registry['snapshot']['content'] ?? null;
        ksort($sources, SORT_STRING);
        foreach ($sources as $relativePath => $source) {
            $rewritten = $this->planSource(
                $relativePath,
                $source,
                $minimum,
                $disenchanter,
                $registry !== null,
                $registrySource,
            );
            if ($rewritten instanceof ResultInterface) {
                return $rewritten;
            }
            $files++;
            $this->recordSourceChange($relativePath, $source['content'], $rewritten[0], $changes, $proposed);
        }

        $planned = $this->includeRegistry($registry, $registrySource, $changes, $files, $proposed);
        return $this->withinPlanLimits($planned['proposed'])
            ? $planned : $this->failure(Status::Failed, DiagnosticCode::PlanLimit);
    }

    /** @param list<Change> $changes
     *  @param array<string, string> $proposed
     */
    private function recordSourceChange(
        string $path,
        string $original,
        string $rewritten,
        array &$changes,
        array &$proposed,
    ): void {
        if ($rewritten !== $original) {
            $changes[] = new Change($path, 'rewrite');
            $proposed[$path] = $rewritten;
        }
    }

    /** @param array<mixed> $promotion */
    private function buildForPromotion(DisenchantScopeInterface $scope, array $promotion): DisenchanterInterface
    {
        $flagSets = $this->promotionFlag($promotion['flagSets'] ?? true);
        $backedEnums = $this->promotionFlag($promotion['backedEnums'] ?? true);
        if ([$flagSets, $backedEnums] === [true, true]) {
            return $this->detectorFactory->buildWithScope($scope);
        }
        if (!$this->detectorFactory instanceof PromotionDisenchanterFactoryInterface) {
            throw new InvalidArgumentException('Unsupported promotion configuration.');
        }
        return $this->detectorFactory->buildWithPromotion($scope, $flagSets, $backedEnums);
    }

    private function promotionFlag(mixed $flag): bool
    {
        if (!is_bool($flag)) {
            throw new InvalidArgumentException('Unsupported promotion configuration.');
        }
        return $flag;
    }

    /** @param array<string, string> $proposed */
    private function withinPlanLimits(array $proposed): bool
    {
        $total = 0;
        foreach ($proposed as $content) {
            $size = strlen($content);
            if ($size > $this->limits->maxFileBytes) {
                return false;
            }
            $total += $size;
            if ($total > $this->limits->maxTotalBytes) {
                return false;
            }
        }
        return true;
    }

    /** @param array{content: string} $source
     *  @return array{0: string}|ResultInterface
     */
    private function planSource(
        string $path,
        array $source,
        int $minimum,
        DisenchanterInterface $disenchanter,
        bool $withRegistry,
        ?string &$registrySource,
    ): array|ResultInterface {
        if (!$withRegistry) {
            return $this->rewriteSource($path, $source, $minimum, $disenchanter);
        }
        if (!$this->validSourcePath($path)) {
            return $this->failure(Status::Failed, DiagnosticCode::PathInvalid);
        }
        $result = $disenchanter->rewriteWithSemConv($source['content'], $minimum, $registrySource, $path);
        $registrySource = $result->semconvSource;
        if (strlen($registrySource) > $this->limits->maxFileBytes) {
            return $this->failure(Status::Failed, DiagnosticCode::InputLimit);
        }
        return [$result->code];
    }

    /** @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     *  @param list<Change> $changes
     *  @param array<string, string> $proposed
     *  @return array{changes: list<Change>, files: int, proposed: array<string, string>}
     */
    private function includeRegistry(
        ?array $registry,
        ?string $content,
        array $changes,
        int $files,
        array $proposed,
    ): array {
        if ($registry !== null && $content !== null && $content !== ($registry['snapshot']['content'] ?? null)) {
            $changes = [new Change($registry['path'], 'registry'), ...$changes];
            $proposed = [$registry['path'] => $content, ...$proposed];
        }
        return ['changes' => $changes, 'files' => $files, 'proposed' => $proposed];
    }

    /**
     * @param array{values: array<string, mixed>, origins: array<string, string>} $configuration
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @return array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|ResultInterface|null
     */
    private function readRegistry(array $configuration, array $sources): array|ResultInterface|null
    {
        $semconv = $configuration['values']['semconv'] ?? null;
        if (!is_array($semconv) || ($semconv['enabled'] ?? false) !== true) {
            return null;
        }
        return $this->readConfiguredRegistry($semconv, $sources);
    }

    /** @param array<mixed> $semconv
     *  @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     *  @return array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|ResultInterface
     */
    private function readConfiguredRegistry(array $semconv, array $sources): array|ResultInterface
    {
        $relative = $this->registryRelativePath($semconv['path'] ?? null, $sources);
        if ($relative === null) {
            return $this->failure(Status::Failed, DiagnosticCode::PathInvalid);
        }
        $remaining = $this->remainingSourceBytes($sources);
        if ($remaining < 1) {
            return $this->failure(Status::Failed, DiagnosticCode::InputLimit);
        }
        return $this->readRegistrySnapshot($relative, $remaining);
    }

    /** @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources */
    private function remainingSourceBytes(array $sources): int
    {
        $remaining = $this->limits->maxTotalBytes;
        foreach ($sources as $source) {
            $remaining -= strlen($source['content']);
        }
        return $remaining;
    }

    /** @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources */
    private function registryRelativePath(mixed $path, array $sources): ?string
    {
        $root = rtrim($this->root, '/');
        $prefix = $root . '/';
        if (!is_string($path) || !str_starts_with($path, $prefix)) {
            return null;
        }
        $relative = substr($path, strlen($prefix));
        if (!$this->validSourcePath($relative) || isset($sources[$relative])) {
            return null;
        }
        return $relative;
    }

    /** @return array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|ResultInterface */
    private function readRegistrySnapshot(string $relative, int $remaining): array|ResultInterface
    {
        try {
            if ($this->safeMissingRegistry($relative)) {
                return ['path' => $relative, 'snapshot' => null];
            }
            $snapshots = $this->reader->read([$relative], $this->limits->maxFileBytes, $remaining);
            return ['path' => $relative, 'snapshot' => $snapshots[$relative]];
        } catch (InputLimitException) {
            return $this->failure(Status::Failed, DiagnosticCode::InputLimit);
        } catch (Throwable) {
            return $this->failure(Status::Failed, DiagnosticCode::PathInvalid);
        }
    }

    private function safeMissingRegistry(string $relative): bool
    {
        if (is_link($this->root)) {
            return false;
        }
        $root = realpath($this->root);
        if ($root === false) {
            return false;
        }
        $parts = explode('/', $relative);
        $name = array_pop($parts);
        $parent = rtrim($root, '/');
        foreach ($parts as $part) {
            $parent .= '/' . $part;
            if (!$this->isRealDirectory($parent)) {
                return false;
            }
        }
        $target = $parent . '/' . $name;
        clearstatcache(true, $target);
        return @lstat($target) === false;
    }

    private function isRealDirectory(string $path): bool
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        return $stat !== false && ($stat['mode'] & 0o170000) === 0o040000;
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
        } catch (ParseFailureException) {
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
        [$format, $verification] = $this->failureOptions($third, $fourth);

        return $this->resultFactory->withDiagnosticCodes(
            self::COMMAND,
            $status,
            false,
            diagnostics: [$code],
            verification: $verification,
            format: $format,
        );
    }

    /**
     * @return array{0: ?string, 1: VerificationStatus}
     */
    private function failureOptions(mixed $third, mixed $fourth): array
    {
        if ($third instanceof VerificationStatus) {
            return [null, $third];
        }
        if (is_string($third)) {
            return [$third, $fourth instanceof VerificationStatus ? $fourth : VerificationStatus::NotAttempted];
        }
        if ($fourth instanceof VerificationStatus) {
            return [null, $fourth];
        }

        return [null, VerificationStatus::NotAttempted];
    }
}
