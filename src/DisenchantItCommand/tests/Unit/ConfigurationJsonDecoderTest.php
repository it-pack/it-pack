<?php

declare(strict_types=1);

namespace Tests\Unit;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use ValueError;

#[CoversClass(ConfigurationJsonDecoder::class)]
final class ConfigurationJsonDecoderTest extends TestCase
{
    public function testAcceptsRepresentativeConfigurationAndPreservesObjectsAndLists(): void
    {
        $decoded = new ConfigurationJsonDecoder(new Validator())->decode(
            '{"version":1,"paths":["src","tests"],"exclude":[],"minOccurrences":2,'
            . '"promotion":{"fqcn":true},"output":{"format":"text","includeSourceDetails":false},'
            . '"verification":{"syntax":true},"semconv":{"enabled":false,"path":null}}',
        );

        self::assertSame(1, $decoded->version);
        self::assertSame(['src', 'tests'], $decoded->paths);
        self::assertSame([], $decoded->exclude);
        self::assertSame(2, $decoded->minOccurrences);
        self::assertInstanceOf(stdClass::class, $decoded->promotion);
        self::assertTrue($decoded->promotion->fqcn);
        self::assertInstanceOf(stdClass::class, $decoded->output);
        self::assertSame('text', $decoded->output->format);
        self::assertInstanceOf(stdClass::class, $decoded->verification);
        self::assertTrue($decoded->verification->syntax);
        self::assertInstanceOf(stdClass::class, $decoded->semconv);
        self::assertNull($decoded->semconv->path);
    }

    public function testAcceptsMinimalConfiguration(): void
    {
        self::assertSame(1, new ConfigurationJsonDecoder(new Validator())->decode('{"version":1}')->version);
    }

    public function testAcceptsFieldLimits(): void
    {
        $json = json_encode([
            'version' => 1,
            'minOccurrences' => 999999,
            'paths' => array_fill(0, 1000, 'src'),
            'exclude' => [str_repeat('a', 4096)],
        ], JSON_THROW_ON_ERROR);
        $decoded = new ConfigurationJsonDecoder(new Validator())->decode($json);
        self::assertIsArray($decoded->paths);
        self::assertIsArray($decoded->exclude);
        self::assertCount(1000, $decoded->paths);
        self::assertSame(999999, $decoded->minOccurrences);
        self::assertSame(str_repeat('a', 4096), $decoded->exclude[0]);
    }

    public function testDuplicateKeysUseLastDecodedValue(): void
    {
        $decoded = new ConfigurationJsonDecoder(new Validator())->decode(
            '{"version":2,"version":1,"minOccurrences":3,"minOccurrences":2,'
            . '"promotion":{"fqcn":false,"fqcn":true}}',
        );

        self::assertSame(1, $decoded->version);
        self::assertSame(2, $decoded->minOccurrences);
        self::assertInstanceOf(stdClass::class, $decoded->promotion);
        self::assertTrue($decoded->promotion->fqcn);
    }

    public function testEscapedDuplicateKeysUseLastDecodedValue(): void
    {
        $decoded = new ConfigurationJsonDecoder(new Validator())->decode(
            '{"version":2,"\\u0076ersion":1,"promotion":{"fqcn":false,"\\u0066qcn":true}}',
        );

        self::assertSame(1, $decoded->version);
        self::assertInstanceOf(stdClass::class, $decoded->promotion);
        self::assertTrue($decoded->promotion->fqcn);
    }

    #[DataProvider('invalidConfigurations')]
    #[CodeceptionDataProvider('invalidConfigurations')]
    public function testRejectsInvalidConfigurations(string $json): void
    {
        $this->assertInvalid($json);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidConfigurations(): iterable
    {
        yield 'array root' => ['[]'];
        yield 'malformed JSON' => ['{"version":'];
        yield 'missing version' => ['{}'];
        yield 'unsupported version' => ['{"version":2}'];
        yield 'string version' => ['{"version":"1"}'];
        yield 'unknown root field' => ['{"version":1,"unknown":true}'];
        yield 'unknown nested field' => ['{"version":1,"promotion":{"unknown":true}}'];
        yield 'paths must be a list' => ['{"version":1,"paths":{}}'];
        yield 'path elements must be strings' => ['{"version":1,"paths":[42]}'];
        yield 'exclude must be a list' => ['{"version":1,"exclude":"vendor"}'];
        yield 'minimum occurrences must be an integer' => ['{"version":1,"minOccurrences":"2"}'];
        yield 'minimum occurrences must be positive' => ['{"version":1,"minOccurrences":0}'];
        yield 'minimum occurrences maximum' => ['{"version":1,"minOccurrences":1000000}'];
        yield 'too many paths' => [
            json_encode(['version' => 1, 'paths' => array_fill(0, 1001, 'src')], JSON_THROW_ON_ERROR),
        ];
        yield 'path too long' => [
            json_encode(['version' => 1, 'paths' => [str_repeat('a', 4097)]], JSON_THROW_ON_ERROR),
        ];
        yield 'empty path' => ['{"version":1,"paths":[""]}'];
        yield 'path control character' => ['{"version":1,"paths":["a\\nb"]}'];
        yield 'stream wrapper path' => ['{"version":1,"paths":["file://src"]}'];
        yield 'promotion must be an object' => ['{"version":1,"promotion":[]}'];
        yield 'fqcn must be boolean' => ['{"version":1,"promotion":{"fqcn":1}}'];
        yield 'output format must be a string' => ['{"version":1,"output":{"format":false}}'];
        yield 'verification syntax must be boolean' => ['{"version":1,"verification":{"syntax":"true"}}'];
        yield 'semconv path must be nullable string' => ['{"version":1,"semconv":{"path":42}}'];
        yield 'last duplicate is invalid' => ['{"version":1,"version":2}'];
        yield 'last escaped duplicate is invalid' => ['{"version":1,"\\u0076ersion":"1"}'];
    }

    #[DataProvider('forbiddenPathCharacters')]
    #[CodeceptionDataProvider('forbiddenPathCharacters')]
    public function testRejectsForbiddenCharactersInPaths(string $json): void
    {
        $this->assertInvalid($json);
    }

    /** @return iterable<string, array{string}> */
    public static function forbiddenPathCharacters(): iterable
    {
        foreach (array_merge(range(0, 31), [127]) as $code) {
            foreach ([
                'start' => chr($code) . 'src',
                'middle' => 's' . chr($code) . 'rc',
                'end' => 'src' . chr($code),
            ] as $position => $path) {
                foreach ([
                    'paths' => ['paths' => [$path]],
                    'exclude' => ['exclude' => [$path]],
                    'semconv.path' => ['semconv' => ['path' => $path]],
                ] as $field => $configuration) {
                    yield sprintf('%s control %02x at %s', $field, $code, $position) => [
                        json_encode(['version' => 1] + $configuration, JSON_THROW_ON_ERROR),
                    ];
                }
            }
        }
    }

    public function testRejectsOversizedInput(): void
    {
        $this->assertInvalid(str_repeat(' ', 262145));
    }

    public function testAcceptsExactByteLimit(): void
    {
        $json = '{"version":1}';
        self::assertInstanceOf(
            stdClass::class,
            new ConfigurationJsonDecoder(new Validator())->decode($json . str_repeat(' ', 262144 - strlen($json))),
        );
    }

    public function testRejectsExcessiveDepth(): void
    {
        $this->assertInvalid('{"version":' . str_repeat('[', 32) . '0' . str_repeat(']', 32) . ',"version":1}');
    }

    public function testAcceptsExactlyThirtyTwoContainers(): void
    {
        $json = '{"version":' . str_repeat('[', 31) . '0' . str_repeat(']', 31) . ',"version":1}';
        self::assertSame(1, new ConfigurationJsonDecoder(new Validator())->decode($json)->version);
    }

    private function assertInvalid(string $json): void
    {
        $this->expectException(ValueError::class);
        new ConfigurationJsonDecoder(new Validator())->decode($json);
    }
}
