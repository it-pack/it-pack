<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use InvalidArgumentException;
use ItPack\ConfigureIt\Contract\ConfigurationDocumentFactoryInterface;
use ItPack\ConfigureIt\Contract\ConfigurationFactoryInterface;
use ItPack\ConfigureIt\Contract\ConfigurationPipelineInterface;
use ItPack\ConfigureIt\Contract\ConfigurationReaderInterface;
use ItPack\ConfigureIt\Contract\ConfigurationResolverInterface;
use ItPack\ConfigureIt\Contract\ConfigurationSchemaInterface;
use ItPack\ConfigureIt\Contract\Execution\ResolutionReporterInterface;
use ItPack\ConfigureIt\Core\ConfigurationLoaderFactory;
use ItPack\ConfigureIt\Core\ConfigurationResolver;
use ItPack\ConfigureIt\Core\ConfigurationSnapshotFactory;
use ItPack\ConfigureIt\Execution\OccurrenceFactory;

final readonly class CommandConfigurationFactory implements ConfigurationFactoryInterface
{
    public function __construct(
        private ConfigurationDocumentFactoryInterface $documents,
        private ConfigurationPipelineInterface $pipeline,
    ) {
    }

    public function build(
        iterable $loaders,
        ConfigurationReaderInterface $reader,
        ?ConfigurationSchemaInterface $schema = null,
        iterable $sources = [],
        array $processors = [],
        ?ResolutionReporterInterface $reporter = null,
        bool $failOnWarnings = false,
    ): ConfigurationResolverInterface {
        if ([] !== $processors) {
            throw new InvalidArgumentException('Processors are not supported; use the injected pipeline.');
        }
        return new ConfigurationResolver(
            reader: $reader,
            loaders: new ConfigurationLoaderFactory($loaders),
            pipeline: $this->pipeline,
            occurrenceFactory: new OccurrenceFactory(),
            documentFactory: $this->documents,
            snapshotFactory: new ConfigurationSnapshotFactory(),
            schema: $schema,
            reporter: $reporter,
            sources: $sources,
            failOnWarnings: $failOnWarnings,
        );
    }
}
