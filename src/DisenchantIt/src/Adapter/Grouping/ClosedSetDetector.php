<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Adapter\Grouping;

use ItPack\DisenchantIt\Contract\Grouping\ClosedSetDetectorInterface;
use ItPack\DisenchantIt\ValueObject\Candidate\Candidate;
use ItPack\DisenchantIt\ValueObject\Candidate\CandidateInterface;
use ItPack\DisenchantIt\ValueObject\Candidate\GroupedCandidate;
use ItPack\DisenchantIt\ValueObject\Candidate\GroupedCandidateInterface;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralInterface;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralRole;
use ItPack\DisenchantIt\ValueObject\Source\NamingContextInterface;

/**
 * Flags detected candidates that form a closed set suitable for promotion to a
 * backed enum (Phase 2, S2.3).
 *
 * Detection groups occurrences by their shared naming context (a single variable
 * / parameter / array-key name), NOT by literal value — a closed set is exactly
 * a small, stable group of distinct values that all live in one such context.
 * When the aggregated group qualifies it is emitted as one closed GroupedCandidate
 * (covering every value occurrence), otherwise the original per-value candidates
 * pass through unchanged to be promoted as ordinary constants.
 *
 * A group qualifies when:
 *   (a) every member shares one LiteralKind (all string, or all int),
 *   (b) every member shares one variable / parameter / array-key name, and
 *   (c) the distinct-value count is small and stable (>= 2, <= MAX_DISTINCT).
 *
 * Array-key literals are excluded from set membership (the key is the context,
 * not a member), so `['status' => 'new', ...]` yields cases New/Active/Closed
 * without dragging the `'status'` key into the enum as a case.
 */
final readonly class ClosedSetDetector implements ClosedSetDetectorInterface
{
    private const int MIN_DISTINCT = 2;

    private const int MAX_DISTINCT = 12;

    /**
     * @param array<string, CandidateInterface> $candidates keyed by grouping key.
     * @return array<string, GroupedCandidateInterface> re-keyed by context (closed
     *         sets) or by original literal value (ordinary candidates).
     */
    public function detect(array $candidates): array
    {
        /** @var array<string, list<LiteralInterface>> $byContext */
        $byContext = [];
        foreach ($candidates as $candidate) {
            foreach ($candidate->occurrences as $lit) {
                $byContext[$this->contextKey($lit)][] = $lit;
            }
        }

        /** @var array<string, array{variable: string, members: list<LiteralInterface>}> $closed */
        $closed = [];
        foreach ($byContext as $key => $occurrences) {
            if (!str_starts_with($key, 'ctx:')) {
                continue;
            }
            $members = $this->setMembers($occurrences);
            $variable = substr($key, 4);
            if ($variable === false) {
                continue;
            }
            if ($this->isClosedSet($members)) {
                $closed[$key] = ['variable' => $variable, 'members' => $members];
            }
        }

        $groups = [];

        foreach ($closed as $key => $info) {
            $groups[$key] = new GroupedCandidate(
                new Candidate($info['members'][0]->value, $info['variable'], $info['members']),
                true,
                $info['variable'],
            );
        }

        // Preserve occurrences outside closed contexts as ordinary candidates.
        foreach ($candidates as $valueKey => $candidate) {
            $remaining = array_values(array_filter(
                $candidate->occurrences,
                fn (LiteralInterface $lit): bool => !isset($closed[$this->contextKey($lit)]),
            ));
            if ($remaining === []) {
                continue;
            }
            $groupKey = $valueKey;
            while (isset($groups[$groupKey]) || ($groupKey !== $valueKey && isset($candidates[$groupKey]))) {
                $groupKey .= ':residual';
            }
            $groups[$groupKey] = new GroupedCandidate(
                count($remaining) === count($candidate->occurrences)
                    ? $candidate
                    : new Candidate($candidate->value, $candidate->constantName, $remaining),
                false,
            );
        }

        return $groups;
    }

    /**
     * @param list<LiteralInterface> $occurrences
     */
    private function isClosedSet(array $occurrences): bool
    {
        if (count($occurrences) < self::MIN_DISTINCT) {
            return false;
        }

        $kind = $occurrences[0]->kind;
        $distinct = [];
        foreach ($occurrences as $lit) {
            if ($lit->kind !== $kind) {
                return false;
            }
            $ctx = $lit->namingContext;
            if (!$ctx instanceof NamingContextInterface || $ctx->variableName === null) {
                return false;
            }
            $distinct[$lit->value] = true;
        }

        $distinctCount = count($distinct);

        return $distinctCount >= self::MIN_DISTINCT && $distinctCount <= self::MAX_DISTINCT;
    }

    /**
     * @param list<LiteralInterface> $occurrences
     * @return list<LiteralInterface>
     */
    private function setMembers(array $occurrences): array
    {
        return array_values(array_filter(
            $occurrences,
            static fn (LiteralInterface $lit): bool => $lit->role !== LiteralRole::ArrayKeyLiteral
                && $lit->role !== LiteralRole::ArrayKey,
        ));
    }

    private function contextKey(LiteralInterface $lit): string
    {
        if ($lit->role === LiteralRole::ArrayKeyLiteral || $lit->role === LiteralRole::ArrayKey) {
            return 'val:' . $lit->value;
        }

        $ctx = $lit->namingContext;
        if ($ctx instanceof NamingContextInterface && $ctx->variableName !== null) {
            return 'ctx:' . $ctx->variableName;
        }

        return 'val:' . $lit->value;
    }
}
