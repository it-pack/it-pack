<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Factory;

use ItPack\DisenchantIt\Adapter\Grouping\ClosedSetDetector;
use ItPack\DisenchantIt\Adapter\Naming\ConstantNameResolver;
use ItPack\DisenchantIt\Adapter\Reporting\NullExecutionRecorder;
use ItPack\DisenchantIt\Adapter\Rewriting\LineBasedRewriter;
use ItPack\DisenchantIt\Adapter\SemConv\SemConvAliasRewriter;
use ItPack\DisenchantIt\Adapter\SemConv\SemConvCollector;
use ItPack\DisenchantIt\Contract\DisenchanterFactoryInterface;
use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantIt\Contract\Grouping\ClosedSetDetectorInterface;
use ItPack\DisenchantIt\Contract\Naming\DictionaryNameResolverInterface;
use ItPack\DisenchantIt\Contract\Reporting\ExecutionRecorderInterface;
use ItPack\DisenchantIt\Contract\Reporting\VerificationObserverInterface;
use ItPack\DisenchantIt\Contract\Rewriting\RewriterInterface;
use ItPack\DisenchantIt\Contract\SemConv\SemConvAliasRewriterInterface;
use ItPack\DisenchantIt\Contract\SemConv\SemConvCollectorInterface;
use ItPack\DisenchantIt\Contract\SemConv\SemConvStoreInterface;
use ItPack\DisenchantIt\Core\Disenchanter;
use ItPack\DisenchantIt\ValueObject\Naming\NamePolicy;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScope;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScopeInterface;
use ItPack\DisenchantIt\ValueObject\SemConv\SemConvConfig;
use PhpParser\ParserFactory;

/**
 * Composition root for the detection + placement (+ SemConv) orchestrator.
 * Pulls the scanner/filter/grouper from the DetectorFactory, the name resolver,
 * the promotion-target seam (Phase 2) and closed-set detector, the line-based
 * rewriter, and the SemConv collector + alias rewriter (both built from one
 * SemConvConfig), then assembles the Disenchanter.
 */
final readonly class DisenchanterFactory implements DisenchanterFactoryInterface
{
    public function __construct(
        // @phpstan-ignore shipmonk.deadProperty.neverRead
        private DetectorFactory $detectors,
        // @phpstan-ignore shipmonk.deadProperty.neverRead
        private PromotionTargetFactory $promotion,
        // @phpstan-ignore shipmonk.deadProperty.neverRead
        private RewriterInterface $rewriter,
        // @phpstan-ignore shipmonk.deadProperty.neverRead
        private SemConvCollectorInterface $semconvCollector,
        // @phpstan-ignore shipmonk.deadProperty.neverRead
        private SemConvAliasRewriterInterface $semconvAliasRewriter,
        // @phpstan-ignore shipmonk.deadProperty.neverRead
        private ClosedSetDetectorInterface $closedSetDetector,
        // @phpstan-ignore shipmonk.deadProperty.neverRead
        private ?ExecutionRecorderInterface $recorder = null,
        // @phpstan-ignore shipmonk.deadProperty.neverRead
        private ?VerificationObserverInterface $observer = null,
        private ?NamePolicy $namePolicy = null,
        private ?DictionaryNameResolverInterface $dictionary = null,
    ) {
    }

    public static function create(
        bool $convertFqcnToClassConst = false,
        ?ExecutionRecorderInterface $recorder = null,
        ?NamePolicy $namePolicy = null,
        ?DictionaryNameResolverInterface $dictionary = null,
        ?SemConvStoreInterface $semconvStore = null,
        ?VerificationObserverInterface $observer = null,
        bool $flagSets = true,
        bool $backedEnums = true,
    ): self {
        return self::createWithScope(
            DisenchantScope::default()->withConvertFqcnToClassConst($convertFqcnToClassConst),
            $recorder,
            $namePolicy,
            $dictionary,
            $semconvStore,
            $observer,
            $flagSets,
            $backedEnums,
        );
    }

    public static function createWithScope(
        DisenchantScopeInterface $scope,
        ?ExecutionRecorderInterface $recorder = null,
        ?NamePolicy $namePolicy = null,
        ?DictionaryNameResolverInterface $dictionary = null,
        ?SemConvStoreInterface $semconvStore = null,
        ?VerificationObserverInterface $observer = null,
        bool $flagSets = true,
        bool $backedEnums = true,
    ): self {
        $semconvConfig = new SemConvConfig();

        $parser = new ParserFactory()->createForNewestSupportedVersion();

        return new self(
            DetectorFactory::createWithScope($scope),
            PromotionTargetFactory::create(
                $scope->isConvertFqcnToClassConst(),
                $namePolicy,
                $dictionary,
                $flagSets,
                $backedEnums,
            ),
            new LineBasedRewriter($parser),
            new SemConvCollector($semconvConfig, $semconvStore, $parser),
            new SemConvAliasRewriter($semconvConfig, $parser),
            new ClosedSetDetector(),
            $recorder,
            $observer,
            $namePolicy,
            $dictionary,
        );
    }

    public function build(): DisenchanterInterface
    {
        return new Disenchanter(
            $this->detectors->build(),
            $this->detectors->buildFilter(),
            $this->detectors->buildGrouper(),
            ConstantNameResolver::create($this->namePolicy, $this->dictionary),
            $this->promotion->build(),
            $this->rewriter,
            $this->semconvCollector,
            $this->semconvAliasRewriter,
            $this->recorder ?? new NullExecutionRecorder(),
            $this->closedSetDetector,
            $this->observer,
        );
    }
}
