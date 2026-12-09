<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use InvalidArgumentException;
use ItPack\ConfigureIt\Contract\ConfigurationPipelineInterface;
use ItPack\ConfigureIt\Core\ConfigurationDocumentFactory;
use ItPack\ConfigureIt\Core\ConfigurationPipeline;
use ItPack\ConfigureIt\ValueObject\Format;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use ItPack\DisenchantItCommand\Adapter\ConfigurationNetteSchema;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConfigurationNetteSchema::class)]
final class ConfigurationNetteSchemaTest extends TestCase
{
    /** @param array<string, mixed> $configuration */
    #[DataProvider('configurations')]
    #[\Codeception\Attribute\DataProvider('configurations')]
    public function testPublishedSchemaParity(array $configuration, bool $valid): void
    {
        $json = json_encode((object) $configuration, JSON_THROW_ON_ERROR);
        $schema = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../schema/configuration.schema.json'),
            false,
            512,
            JSON_THROW_ON_ERROR,
        );
        $validator = new Validator();
        $decoded = json_decode($json);
        self::assertSame($valid, $validator->validate($decoded, $schema) === Validator::ERROR_NONE);

        $factory = new ConfigurationDocumentFactory();
        $graph = new ConfigurationPipeline()->run([$factory->build($configuration, Format::JSON, 'test')]);
        self::assertSame($valid, ConfigurationNetteSchema::create()->validate($graph)->valid());
    }

    /** @return array<string, array{array<string, mixed>, bool}> */
    public static function configurations(): array
    {
        return [
            'minimal' => [['version' => 1], true],
            'scope exclusion' => [['version' => 1, 'scope' => ['excludeLiteralValues' => ['private_token']]], true],
            'scope zero limit' => [['version' => 1, 'scope' => ['maxHeredocBodyChars' => 0]], true],
            'scope namespace unsupported' => [['version' => 1, 'scope' => ['includeNamespaces' => ['App']]], false],
            'naming policy' => [['version' => 1, 'naming' => ['prefix' => 'APP_', 'casing' => 'upper_snake']], true],
            'dictionary' => [['version' => 1, 'dictionary' => ['token' => 'TOKEN']], true],
            'invalid casing' => [['version' => 1, 'naming' => ['casing' => 'title']], false],
            'invalid affix' => [['version' => 1, 'naming' => ['prefix' => 'bad-']], false],
            'invalid dictionary name' => [['version' => 1, 'dictionary' => ['token' => '1BAD']], false],
            'invalid dictionary type' => [['version' => 1, 'dictionary' => ['token' => true]], false],
            'scope negative limit' => [['version' => 1, 'scope' => ['maxHeredocBodyChars' => -1]], false],
            'scope excessive limit' => [['version' => 1, 'scope' => ['maxHeredocBodyChars' => 1000001]], false],
            'scope invalid value' => [['version' => 1, 'scope' => ['excludeLiteralValues' => [true]]], false],
            'scope null list' => [['version' => 1, 'scope' => ['includePaths' => null]], false],
            'scope null' => [['version' => 1, 'scope' => null], false],
            'missing version' => [[], false],
            'wrong version' => [['version' => 2], false],
            'empty paths list' => [['version' => 1, 'paths' => []], true],
            'empty path' => [['version' => 1, 'paths' => ['']], false],
            'path at byte limit' => [['version' => 1, 'paths' => [str_repeat('a', 4096)]], true],
            'path over byte limit' => [['version' => 1, 'paths' => [str_repeat('a', 4097)]], false],
            'path control' => [['version' => 1, 'paths' => ["src\n"]], false],
            'path scheme' => [['version' => 1, 'paths' => ['file://src']], false],
            'too many paths' => [['version' => 1, 'paths' => array_fill(0, 1001, 'src')], false],
            'empty exclusion' => [['version' => 1, 'exclude' => ['']], false],
            'exclusion colon' => [['version' => 1, 'exclude' => ['foo:bar']], true],
            'exclusion backslash' => [['version' => 1, 'exclude' => ['foo\\bar']], true],
            'exclusion scheme' => [['version' => 1, 'exclude' => ['file://src']], false],
            'null semconv path' => [['version' => 1, 'semconv' => ['path' => null]], true],
            'empty semconv path' => [['version' => 1, 'semconv' => ['path' => '']], false],
            'semconv path control' => [['version' => 1, 'semconv' => ['path' => "a\x7f"]], false],
            'semconv path scheme' => [['version' => 1, 'semconv' => ['path' => 'file://x']], false],
            'semconv path too long' => [['version' => 1, 'semconv' => ['path' => str_repeat('a', 4097)]], false],
            'minimum occurrence' => [['version' => 1, 'minOccurrences' => 1], true],
            'invalid occurrence' => [['version' => 1, 'minOccurrences' => 0], false],
            'occurrence maximum' => [['version' => 1, 'minOccurrences' => 999999], true],
            'occurrence above maximum' => [['version' => 1, 'minOccurrences' => 1000000], false],
            'occurrence string' => [['version' => 1, 'minOccurrences' => '1'], false],
            'occurrence fraction' => [['version' => 1, 'minOccurrences' => 1.5], false],
            'occurrence null' => [['version' => 1, 'minOccurrences' => null], false],
            'version string' => [['version' => '1'], false],
            'version boolean' => [['version' => true], false],
            'version null' => [['version' => null], false],
            'null paths' => [['version' => 1, 'paths' => null], false],
            'null exclusions' => [['version' => 1, 'exclude' => null], false],
            'null promotion' => [['version' => 1, 'promotion' => null], false],
            'null output' => [['version' => 1, 'output' => null], false],
            'null verification' => [['version' => 1, 'verification' => null], false],
            'null semconv' => [['version' => 1, 'semconv' => null], false],
            'path null' => [['version' => 1, 'paths' => [null]], false],
            'path number' => [['version' => 1, 'paths' => [1]], false],
            'exclusion null' => [['version' => 1, 'exclude' => [null]], false],
            'exclusion boolean' => [['version' => 1, 'exclude' => [true]], false],
            'paths at item limit' => [['version' => 1, 'paths' => array_fill(0, 1000, 'src')], true],
            'exclusions at item limit' => [['version' => 1, 'exclude' => array_fill(0, 1000, 'src')], true],
            'exclusions above item limit' => [['version' => 1, 'exclude' => array_fill(0, 1001, 'src')], false],
            'fqcn true' => [['version' => 1, 'promotion' => ['fqcn' => true]], true],
            'fqcn false' => [['version' => 1, 'promotion' => ['fqcn' => false]], true],
            'fqcn string' => [['version' => 1, 'promotion' => ['fqcn' => 'true']], false],
            'fqcn null' => [['version' => 1, 'promotion' => ['fqcn' => null]], false],
            'flag sets false' => [['version' => 1, 'promotion' => ['flagSets' => false]], true],
            'flag sets string' => [['version' => 1, 'promotion' => ['flagSets' => 'false']], false],
            'flag sets null' => [['version' => 1, 'promotion' => ['flagSets' => null]], false],
            'backed enums false' => [['version' => 1, 'promotion' => ['backedEnums' => false]], true],
            'backed enums number' => [['version' => 1, 'promotion' => ['backedEnums' => 0]], false],
            'backed enums null' => [['version' => 1, 'promotion' => ['backedEnums' => null]], false],
            'syntax false' => [['version' => 1, 'verification' => ['syntax' => false]], true],
            'syntax number' => [['version' => 1, 'verification' => ['syntax' => 1]], false],
            'syntax null' => [['version' => 1, 'verification' => ['syntax' => null]], false],
            'semconv enabled true' => [['version' => 1, 'semconv' => ['enabled' => true]], true],
            'semconv enabled string' => [['version' => 1, 'semconv' => ['enabled' => 'false']], false],
            'semconv enabled null' => [['version' => 1, 'semconv' => ['enabled' => null]], false],
            'semconv path number' => [['version' => 1, 'semconv' => ['path' => 1]], false],
            'source details false' => [['version' => 1, 'output' => ['includeSourceDetails' => false]], true],
            'source details number' => [['version' => 1, 'output' => ['includeSourceDetails' => 1]], false],
            'source details null' => [['version' => 1, 'output' => ['includeSourceDetails' => null]], false],
            'format text' => [['version' => 1, 'output' => ['format' => 'text']], true],
            'format number' => [['version' => 1, 'output' => ['format' => 1]], false],
            'format null' => [['version' => 1, 'output' => ['format' => null]], false],
            'findings below minimum' => [['version' => 1, 'output' => ['maxFindings' => 0]], false],
            'findings minimum' => [['version' => 1, 'output' => ['maxFindings' => 1]], true],
            'findings string' => [['version' => 1, 'output' => ['maxFindings' => '1']], false],
            'findings null' => [['version' => 1, 'output' => ['maxFindings' => null]], false],
            'report bytes below minimum' => [['version' => 1, 'output' => ['maxReportBytes' => 0]], false],
            'report bytes minimum' => [['version' => 1, 'output' => ['maxReportBytes' => 1]], true],
            'report bytes maximum' => [['version' => 1, 'output' => ['maxReportBytes' => 67108864]], true],
            'report bytes above maximum' => [['version' => 1, 'output' => ['maxReportBytes' => 67108865]], false],
            'report bytes boolean' => [['version' => 1, 'output' => ['maxReportBytes' => true]], false],
            'report bytes null' => [['version' => 1, 'output' => ['maxReportBytes' => null]], false],
            'diagnostics below minimum' => [['version' => 1, 'output' => ['maxDiagnostics' => 0]], false],
            'diagnostics minimum' => [['version' => 1, 'output' => ['maxDiagnostics' => 1]], true],
            'diagnostics maximum' => [['version' => 1, 'output' => ['maxDiagnostics' => 1000]], true],
            'diagnostics above maximum' => [['version' => 1, 'output' => ['maxDiagnostics' => 1001]], false],
            'diagnostics fraction' => [['version' => 1, 'output' => ['maxDiagnostics' => 1.5]], false],
            'diagnostics null' => [['version' => 1, 'output' => ['maxDiagnostics' => null]], false],
            'events below minimum' => [['version' => 1, 'output' => ['maxRecorderEvents' => 0]], false],
            'events minimum' => [['version' => 1, 'output' => ['maxRecorderEvents' => 1]], true],
            'events maximum' => [['version' => 1, 'output' => ['maxRecorderEvents' => 100000]], true],
            'events above maximum' => [['version' => 1, 'output' => ['maxRecorderEvents' => 100001]], false],
            'events string' => [['version' => 1, 'output' => ['maxRecorderEvents' => '1']], false],
            'events null' => [['version' => 1, 'output' => ['maxRecorderEvents' => null]], false],
            'valid output' => [['version' => 1, 'output' => ['format' => 'json', 'maxFindings' => 10000]], true],
            'invalid output format' => [['version' => 1, 'output' => ['format' => 'xml']], false],
            'invalid output limit' => [['version' => 1, 'output' => ['maxFindings' => 10001]], false],
            'unknown property' => [['version' => 1, 'unknown' => true], false],
            'unknown nested property' => [['version' => 1, 'output' => ['unknown' => true]], false],
        ];
    }

    #[DataProvider('nullSections')]
    #[\Codeception\Attribute\DataProvider('nullSections')]
    public function testInjectedPipelineRejectsNullSection(string $section): void
    {
        $factory = new ConfigurationDocumentFactory();
        $graph = new ConfigurationPipeline()->run([
            $factory->build(['version' => 1, $section => null], Format::JSON, 'injected'),
        ]);
        $pipeline = $this->createMock(ConfigurationPipelineInterface::class);
        $pipeline->expects($this->once())->method('run')->willReturn($graph);
        $resolver = new ConfigurationResolver(
            new ConfigurationJsonDecoder(new Validator()),
            $factory,
            $pipeline,
            ConfigurationNetteSchema::create(),
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid configuration.');
        $resolver->resolve('/tmp', null);
    }

    /** @return array<string, array{string}> */
    public static function nullSections(): array
    {
        return [
            'paths' => ['paths'],
            'exclude' => ['exclude'],
            'promotion' => ['promotion'],
            'output' => ['output'],
            'verification' => ['verification'],
            'semconv' => ['semconv'],
        ];
    }

    /** @param array<string, mixed> $configuration */
    #[DataProvider('differentSchemaResults')]
    #[\Codeception\Attribute\DataProvider('differentSchemaResults')]
    public function testSchemasCanHaveDifferentResults(
        array $configuration,
        bool $draftValid,
        bool $operationalValid,
    ): void {
        $schema = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../schema/configuration.schema.json'),
            false,
            512,
            JSON_THROW_ON_ERROR,
        );
        $json = json_encode((object) $configuration, JSON_THROW_ON_ERROR);
        $validator = new Validator();
        $decoded = json_decode($json);
        self::assertSame($draftValid, $validator->validate($decoded, $schema) === Validator::ERROR_NONE);

        $factory = new ConfigurationDocumentFactory();
        $graph = new ConfigurationPipeline()->run([$factory->build($configuration, Format::JSON, 'test')]);
        self::assertSame($operationalValid, ConfigurationNetteSchema::create()->validate($graph)->valid());
    }

    /** @return array<string, array{array<string, mixed>, bool, bool}> */
    public static function differentSchemaResults(): array
    {
        return [
            'path at byte limit' => [['version' => 1, 'paths' => [str_repeat('é', 2048)]], true, true],
            'path over byte limit' => [['version' => 1, 'paths' => [str_repeat('é', 2049)]], true, false],
            'path at character limit' => [['version' => 1, 'paths' => [str_repeat('é', 4096)]], true, false],
            'path over character limit' => [['version' => 1, 'paths' => [str_repeat('é', 4097)]], false, false],
            'exclusion at byte limit' => [['version' => 1, 'exclude' => [str_repeat('é', 2048)]], true, true],
            'exclusion over byte limit' => [['version' => 1, 'exclude' => [str_repeat('é', 2049)]], true, false],
            'exclusion over character limit' => [['version' => 1, 'exclude' => [str_repeat('é', 4097)]], false, false],
            'semconv at byte limit' => [['version' => 1, 'semconv' => ['path' => str_repeat('é', 2048)]], true, true],
            'semconv over byte limit' => [
                ['version' => 1, 'semconv' => ['path' => str_repeat('é', 2049)]], true, false,
            ],
            'semconv over character limit' => [
                ['version' => 1, 'semconv' => ['path' => str_repeat('é', 4097)]], false, false,
            ],
        ];
    }
}
