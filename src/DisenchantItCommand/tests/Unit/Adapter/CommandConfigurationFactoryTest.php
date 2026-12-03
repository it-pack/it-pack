<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use ItPack\ConfigureIt\Contract\ConfigurationDocumentFactoryInterface;
use ItPack\ConfigureIt\Contract\ConfigurationPipelineInterface;
use ItPack\ConfigureIt\Contract\ConfigurationReaderInterface;
use ItPack\ConfigureIt\Contract\ConfigurationResolverInterface;
use ItPack\ConfigureIt\Contract\ConfigurationSchemaInterface;
use ItPack\ConfigureIt\Contract\Execution\ResolutionReporterInterface;
use ItPack\ConfigureIt\Core\ConfigurationResolver;
use ItPack\DisenchantItCommand\Adapter\CommandConfigurationFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CommandConfigurationFactory::class)]
final class CommandConfigurationFactoryTest extends TestCase
{
    public function testBuildReturnsResolverWithCustomPipelineAndFactory(): void
    {
        $documents = $this->createMock(ConfigurationDocumentFactoryInterface::class);
        $pipeline = $this->createMock(ConfigurationPipelineInterface::class);
        $factory = new CommandConfigurationFactory($documents, $pipeline);
        $reader = $this->createMock(ConfigurationReaderInterface::class);
        $schema = $this->createMock(ConfigurationSchemaInterface::class);

        $resolver = $factory->build([], $reader, $schema);

        self::assertInstanceOf(ConfigurationResolver::class, $resolver);
    }

    public function testBuildAcceptsNullSchema(): void
    {
        $documents = $this->createMock(ConfigurationDocumentFactoryInterface::class);
        $pipeline = $this->createMock(ConfigurationPipelineInterface::class);
        $factory = new CommandConfigurationFactory($documents, $pipeline);
        $reader = $this->createMock(ConfigurationReaderInterface::class);

        $resolver = $factory->build([], $reader);

        self::assertInstanceOf(ConfigurationResolverInterface::class, $resolver);
    }

    public function testBuildForwardsProcessorsAndReporterParameters(): void
    {
        $documents = $this->createMock(ConfigurationDocumentFactoryInterface::class);
        $pipeline = $this->createMock(ConfigurationPipelineInterface::class);
        $factory = new CommandConfigurationFactory($documents, $pipeline);
        $reader = $this->createMock(ConfigurationReaderInterface::class);
        $reporter = $this->createMock(ResolutionReporterInterface::class);

        $resolver = $factory->build([], $reader, null, [], [], $reporter, true);

        self::assertInstanceOf(ConfigurationResolver::class, $resolver);
    }
}
