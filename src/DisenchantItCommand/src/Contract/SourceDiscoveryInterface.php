<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

interface SourceDiscoveryInterface
{
    /**
     * Paths and exclusions are normalized root-relative paths; an empty path selects
     * the root. The filesystem port owns root selection and secure containment.
     * Selections may overlap but are all relative to that one root. A registry is
     * validated as a destination, excluded from sources, and counted in total bytes
     * when it exists. Byte limits here inspect metadata only, not source content.
     * Returned paths do not carry identity and cannot safely authorize a later read;
     * secure snapshot/identity handoff and bounded reads are not implemented here.
     *
     * @param list<string> $paths
     * @param list<string> $exclusions
     * @return list<string>
     */
    public function discover(array $paths, array $exclusions = [], ?string $registry = null): array;
}
