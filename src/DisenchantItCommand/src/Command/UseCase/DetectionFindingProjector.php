<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantIt\Exception\ParseFailureException;
use ItPack\DisenchantIt\Exception\SourceTooLargeException;
use ItPack\DisenchantIt\ValueObject\Candidate\CandidateInterface;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\Finding;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;

final readonly class DetectionFindingProjector implements DetectionFindingProjectorInterface
{
    public function __construct(private int $maxFindings = ResultInterface::MAX_FINDINGS)
    {
    }

    /**
     * @param array<string, array{content: string, fingerprint: string}> $sources
     * @return list<Finding>|DiagnosticCode|null
     */
    public function project(DisenchanterInterface $detector, array $sources, int $minimum): array|DiagnosticCode|null
    {
        $findings = [];
        foreach ($sources as $path => $source) {
            $candidates = $this->detect($detector, $source['content'], $path);
            if ($candidates instanceof DiagnosticCode) {
                return $candidates;
            }
            foreach ($candidates as $candidate) {
                if (!$this->appendCandidate($findings, $path, $candidate, $minimum)) {
                    return null;
                }
            }
        }

        usort($findings, static fn (Finding $a, Finding $b): int =>
            [$a->path, $a->line, $a->role] <=> [$b->path, $b->line, $b->role]);

        return $findings;
    }

    /** @return array<string, CandidateInterface>|DiagnosticCode */
    private function detect(DisenchanterInterface $detector, string $content, string $path): array|DiagnosticCode
    {
        try {
            return $detector->detect($content, $path);
        } catch (ParseFailureException) {
            return DiagnosticCode::ParseFailed;
        } catch (SourceTooLargeException) {
            return DiagnosticCode::InputLimit;
        }
    }

    /** @param list<Finding> $findings */
    private function appendCandidate(array &$findings, string $path, CandidateInterface $candidate, int $minimum): bool
    {
        if ($candidate->count() < $minimum) {
            return true;
        }
        foreach ($candidate->occurrences as $literal) {
            if (count($findings) >= min($this->maxFindings, ResultInterface::MAX_FINDINGS)) {
                return false;
            }
            $findings[] = new Finding($path, $literal->line, $literal->role->value);
        }

        return true;
    }
}
