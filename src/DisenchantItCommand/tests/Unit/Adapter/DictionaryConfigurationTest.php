<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use Codeception\Attribute\DataProvider;
use InvalidArgumentException;
use ItPack\ConfigureIt\Contract\ConfigurationGraphInterface;
use ItPack\ConfigureIt\Contract\ConfigurationPipelineInterface;
use ItPack\ConfigureIt\Core\ConfigurationDocumentFactory;
use ItPack\ConfigureIt\Core\ConfigurationPipeline;
use ItPack\DisenchantItCommand\Adapter\ConfigurationFileLoader;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use ItPack\DisenchantItCommand\Contract\ConfigurationJsonDecoderInterface;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConfigurationFileLoader::class)]
#[CoversClass(ConfigurationResolver::class)]
final class DictionaryConfigurationTest extends TestCase
{
    public function testLoaderEncodesDottedAndNumericKeys(): void
    {
        $loader = new ConfigurationFileLoader(
            new ConfigurationJsonDecoder(new Validator()),
            '/tmp',
            static fn (): array => [],
        );
        self::assertSame(
            ['version' => 1, 'dictionary' => ['d_612e62' => 'FIRST', 'd_3132' => 'SECOND']],
            $loader->load('{"version":1,"dictionary":{"a.b":"FIRST","12":"SECOND"}}')->toArray(),
        );
    }

    public function testLoaderRejectsOversizedDictionaryKey(): void
    {
        $decoder = self::createStub(ConfigurationJsonDecoderInterface::class);
        $decoder->method('decode')->willReturn(['dictionary' => [str_repeat('a', 4097) => 'NAME']]);
        $loader = new ConfigurationFileLoader(
            $decoder,
            '/tmp',
            static fn (): array => [],
        );
        $this->expectException(InvalidArgumentException::class);
        $loader->load('{}');
    }

    public function testLoaderNormalizesExclusionsAndRegistryPath(): void
    {
        $loader = new ConfigurationFileLoader(
            new ConfigurationJsonDecoder(new Validator()),
            '/project',
            static function (mixed $paths, string $base, bool $absolute, bool $exclusion): array {
                self::assertIsArray($paths);
                self::assertIsString($paths[0]);
                return [$base . ($exclusion ? '/excluded/' : '/absolute/') . $paths[0]];
            },
        );
        $result = $loader->load('{"version":1,"exclude":["cache"],"semconv":{"path":"registry.php"}}');
        self::assertSame(['/project/excluded/cache'], $result->toArray()['exclude']);
        $semconv = $result->toArray()['semconv'];
        self::assertIsArray($semconv);
        self::assertSame('/project/absolute/registry.php', $semconv['path']);
    }

    public function testLoaderRejectsNonStringTopLevelKeyFromDecoder(): void
    {
        $decoder = self::createStub(ConfigurationJsonDecoderInterface::class);
        $decoder->method('decode')->willReturn([1 => 'bad']);
        $loader = new ConfigurationFileLoader($decoder, '/tmp', static fn (): array => []);
        $this->expectException(InvalidArgumentException::class);
        $loader->load('{}');
    }

    public function testFileDictionaryRoundTripsThroughResolver(): void
    {
        $directory = sys_get_temp_dir() . '/dictionary-' . bin2hex(random_bytes(8));
        mkdir($directory);
        file_put_contents($directory . '/disenchant.json', '{"version":1,"dictionary":{"a.b":"FIRST","12":"SECOND"}}');
        try {
            $resolver = new ConfigurationResolver(
                new ConfigurationJsonDecoder(new Validator()),
                new ConfigurationDocumentFactory(),
                new ConfigurationPipeline(),
            );
            $result = $resolver->resolve($directory, null);
            self::assertSame(['a.b' => 'FIRST', 12 => 'SECOND'], $result['values']['dictionary']);
            self::assertSame('file', $result['origins']['dictionary.d_612e62']);
        } finally {
            unlink($directory . '/disenchant.json');
            rmdir($directory);
        }
    }

    #[DataProvider('invalidDictionaries')]
    public function testResolverRejectsMalformedPipelineDictionary(mixed $dictionary): void
    {
        $graph = self::createStub(ConfigurationGraphInterface::class);
        $graph->method('nodes')->willReturn([]);
        $graph->method('toArray')->willReturn(['dictionary' => $dictionary]);
        $pipeline = self::createStub(ConfigurationPipelineInterface::class);
        $pipeline->method('run')->willReturn($graph);
        $resolver = new ConfigurationResolver(
            new ConfigurationJsonDecoder(new Validator()),
            new ConfigurationDocumentFactory(),
            $pipeline,
        );
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid configuration.');
        $resolver->resolve('/tmp', null);
    }

    /** @return array<string, array{mixed}> */
    public static function invalidDictionaries(): array
    {
        return [
            'not an array' => ['secret'],
            'integer key' => [[1 => 'NAME']],
            'missing prefix' => [['bad' => 'NAME']],
            'invalid hex' => [['d_zz' => 'NAME']],
            'oversized key' => [['d_' . str_repeat('61', 4097) => 'NAME']],
        ];
    }
}
