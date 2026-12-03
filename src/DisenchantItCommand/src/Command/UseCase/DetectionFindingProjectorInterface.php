<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\Finding;

interface DetectionFindingProjectorInterface
{
    /**
     * @param array<string, array{content: string, fingerprint: string}> $sources
     * @return list<Finding>|DiagnosticCode|null
     */
    public function project(DisenchanterInterface $detector, array $sources, int $minimum): array|DiagnosticCode|null;
}
