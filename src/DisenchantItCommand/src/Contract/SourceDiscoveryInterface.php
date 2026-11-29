<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

interface SourceDiscoveryInterface
{
    /**
     * Paths and exclusions are normalized root-relative paths; an empty path selects
     * the root. The filesystem port owns root selection and containment checks.
     * Selections may overlap but are all relative to that one root. A registry is
     * validated as a destination, excluded from sources, and counted in total bytes
     * when it exists. Byte limits here inspect metadata only, not source content.
     * Returned paths do not carry identity and cannot safely authorize a later read;
     * secure snapshot/identity handoff and bounded reads are not implemented here.
     * Exclusions are case-sensitive and match path components and their descendants.
     * Patterns support `*` and `?` within a component and `**` across components;
     * bracket expressions are rejected. Matching is byte-oriented. An explicitly
     * selected excluded path fails rather than being silently skipped.
     *
     * @param list<string> $paths
     * @param list<string> $exclusions
     * @return list<string>
     */
    public function discover(array $paths, array $exclusions = [], ?string $registry = null): array;
}
