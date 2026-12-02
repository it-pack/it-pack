<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantIt\ValueObject\Candidate\CandidateInterface;
use ItPack\DisenchantItCommand\Command\Report\Finding;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;

final class DetectionFindingProjector implements DetectionFindingProjectorInterface
{
    public function __construct(private readonly int $maxFindings = ResultInterface::MAX_FINDINGS)
    {
    }

    /**
     * @param array<string, array{content: string, fingerprint: string}> $sources
     * @return list<Finding>|null
     */
    public function project(DisenchanterInterface $detector, array $sources, int $minimum): ?array
    {
        $findings = [];
        foreach ($sources as $path => $source) {
            foreach ($detector->detect($source['content'], $path) as $candidate) {
                if ($candidate->count() < $minimum) {
                    continue;
                }
                if (!$this->appendCandidate($findings, $path, $candidate)) {
                    return null;
                }
            }
        }

        usort($findings, static fn (Finding $a, Finding $b): int =>
            [$a->path, $a->line, $a->role] <=> [$b->path, $b->line, $b->role]);

        return $findings;
    }

    /** @param list<Finding> $findings */
    private function appendCandidate(array &$findings, string $path, CandidateInterface $candidate): bool
    {
        foreach ($candidate->occurrences as $literal) {
            if (count($findings) >= min($this->maxFindings, ResultInterface::MAX_FINDINGS)) {
                return false;
            }
            $findings[] = new Finding($path, $literal->line, $literal->role->value);
        }

        return true;
    }
}
