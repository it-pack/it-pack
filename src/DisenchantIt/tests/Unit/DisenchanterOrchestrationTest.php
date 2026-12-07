<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Contract\Detection\StringLiteralDetectorInterface;
use ItPack\DisenchantIt\Contract\Grouping\CandidateFilterInterface;
use ItPack\DisenchantIt\Contract\Grouping\CandidateGrouperInterface;
use ItPack\DisenchantIt\Contract\Grouping\ClosedSetDetectorInterface;
use ItPack\DisenchantIt\Contract\Naming\ConstantNameResolverInterface;
use ItPack\DisenchantIt\Contract\Reporting\ExecutionRecorderInterface;
use ItPack\DisenchantIt\Contract\Rewriting\PromotionTargetInterface;
use ItPack\DisenchantIt\Contract\Rewriting\RewriterInterface;
use ItPack\DisenchantIt\Contract\SemConv\SemConvAliasRewriterInterface;
use ItPack\DisenchantIt\Contract\SemConv\SemConvCollectorInterface;
use ItPack\DisenchantIt\Core\Disenchanter;
use ItPack\DisenchantIt\ValueObject\Candidate\CandidateInterface;
use ItPack\DisenchantIt\ValueObject\Candidate\GroupedCandidate;
use ItPack\DisenchantIt\ValueObject\Result\PromotionArtifact;
use ItPack\DisenchantIt\ValueObject\Rewrite\ConstantPlacementInterface;
use ItPack\DisenchantIt\ValueObject\Rewrite\TargetKind;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(Disenchanter::class)]
final class DisenchanterOrchestrationTest extends Unit
{
    public function testFiltersGroupsAndForwardsFlattenedPlacements(): void
    {
        $belowCandidate = $this->createStub(CandidateInterface::class);
        $belowCandidate->method('count')->willReturn(1);
        $eligibleCandidate = $this->createStub(CandidateInterface::class);
        $eligibleCandidate->method('count')->willReturn(2);
        $below = new GroupedCandidate($belowCandidate);
        $unsupported = new GroupedCandidate($eligibleCandidate);
        $first = new GroupedCandidate($eligibleCandidate);
        $empty = new GroupedCandidate($eligibleCandidate);
        $last = new GroupedCandidate($eligibleCandidate);

        $placement1 = $this->createStub(ConstantPlacementInterface::class);
        $placement2 = $this->createStub(ConstantPlacementInterface::class);
        $artifacts = [
            new PromotionArtifact([], [], TargetKind::Const, [$placement1]),
            new PromotionArtifact([], [], TargetKind::Const),
            new PromotionArtifact([], [], TargetKind::Const, [$placement2]),
        ];
        $closedSet = $this->createMock(ClosedSetDetectorInterface::class);
        $closedSet->expects($this->once())->method('detect')->with([])->willReturn([
            'below' => $below, 'unsupported' => $unsupported, 'first' => $first, 'empty' => $empty, 'last' => $last,
        ]);
        $promotion = $this->createMock(PromotionTargetInterface::class);
        $checked = [];
        $promotion->expects($this->exactly(4))->method('supports')->willReturnCallback(
            static function ($group) use (&$checked, $unsupported): bool {
                $checked[] = $group;

                return $group !== $unsupported;
            },
        );
        $built = [];
        $promotion->expects($this->exactly(3))->method('build')->willReturnCallback(
            static function ($group) use (&$built, $first, $empty, $last, $artifacts): PromotionArtifact {
                $built[] = $group;

                return match (true) {
                    $group === $first => $artifacts[0],
                    $group === $empty => $artifacts[1],
                    $group === $last => $artifacts[2],
                    default => throw new LogicException('Unexpected group'),
                };
            },
        );
        $rewriter = $this->createMock(RewriterInterface::class);
        $rewriter->expects($this->once())->method('rewrite')->with('source', $artifacts)->willReturn('rewritten');
        $collector = $this->createMock(SemConvCollectorInterface::class);
        $collector->expects($this->once())->method('collect')
            ->with([$placement1, $placement2], 'existing registry')->willReturn('merged registry');
        $recorder = $this->createStub(ExecutionRecorderInterface::class);
        $alias = $this->createMock(SemConvAliasRewriterInterface::class);
        $alias->expects($this->once())->method('rewrite')
            ->with('rewritten', [$placement1, $placement2], $recorder)->willReturn('aliased');

        $disenchanter = new Disenchanter(
            $this->createStub(StringLiteralDetectorInterface::class),
            $this->createStub(CandidateFilterInterface::class),
            $this->createStub(CandidateGrouperInterface::class),
            $this->createStub(ConstantNameResolverInterface::class),
            $promotion,
            $rewriter,
            $collector,
            $alias,
            $recorder,
            $closedSet,
        );

        $result = $disenchanter->rewriteWithSemConv('source', 2, 'existing registry');

        $this->assertSame([$unsupported, $first, $empty, $last], $checked);
        $this->assertSame([$first, $empty, $last], $built);
        $this->assertSame('aliased', $result->code);
        $this->assertSame('merged registry', $result->semconvSource);
    }
}
