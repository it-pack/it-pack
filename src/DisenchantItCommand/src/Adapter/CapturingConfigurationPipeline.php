<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use Closure;
use ItPack\ConfigureIt\Contract\ConfigurationDocumentFactoryInterface;
use ItPack\ConfigureIt\Contract\ConfigurationGraphInterface;
use ItPack\ConfigureIt\Contract\ConfigurationPipelineInterface;

final readonly class CapturingConfigurationPipeline implements ConfigurationPipelineInterface
{
    /** @param Closure(ConfigurationGraphInterface): void $capture */
    public function __construct(
        private ConfigurationPipelineInterface $inner,
        private ConfigurationDocumentFactoryInterface $factory,
        private Closure $capture,
    ) {
    }

    public function run(iterable $documents): ConfigurationGraphInterface
    {
        $built = [];
        foreach ($documents as $document) {
            $built[] = $this->factory->build(
                $document->toArray(),
                $document->format(),
                $document->origin(),
                $document->adapter(),
                $document->layerId(),
            );
        }
        $graph = $this->inner->run($built);
        ($this->capture)($graph);

        return $graph;
    }
}
