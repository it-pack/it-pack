<?php

declare(strict_types=1);

namespace Tests\Unit\Adapter;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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

        self::assertSame(1, $decoded['version']);
        self::assertSame(['src', 'tests'], $decoded['paths']);
        self::assertSame([], $decoded['exclude']);
        self::assertSame(2, $decoded['minOccurrences']);
        self::assertSame(['fqcn' => true], $decoded['promotion']);
        self::assertSame(['format' => 'text', 'includeSourceDetails' => false], $decoded['output']);
        self::assertSame(['syntax' => true], $decoded['verification']);
        self::assertSame(['enabled' => false, 'path' => null], $decoded['semconv']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidPathsDataProvider(): array
    {
        $data = [];
        for ($i = 0; $i <= 31; $i++) {
            $control = chr($i);
            foreach (['paths', 'exclude', 'semconv.path'] as $field) {
                $config = $field === 'semconv.path'
                    ? ['version' => 1, 'semconv' => ['path' => $control]]
                    : ['version' => 1, $field => [$control]];
                $json = json_encode($config, JSON_THROW_ON_ERROR);
                $data[$field . ' control ' . dechex($i)] = [$json];
            }
        }
        return $data;
    }

    #[DataProvider('invalidPathsDataProvider')]
    #[CodeceptionDataProvider('invalidPathsDataProvider')]
    public function testRejectsForbiddenCharactersInPaths(string $json): void
    {
        $this->expectException(ValueError::class);
        new ConfigurationJsonDecoder(new Validator())->decode($json);
    }

    public function testRejectsOversizedInput(): void
    {
        $this->expectException(ValueError::class);
        new ConfigurationJsonDecoder(new Validator())->decode(str_repeat('x', 262145));
    }

    public function testAcceptsExactByteLimit(): void
    {
        $padding = str_repeat(' ', 262144 - strlen('{"version":1}'));
        $decoded = new ConfigurationJsonDecoder(new Validator())->decode('{"version":1}' . $padding);
        self::assertSame(['version' => 1], $decoded);
    }

    public function testRejectsExcessiveDepth(): void
    {
        $this->expectException(ValueError::class);
        new ConfigurationJsonDecoder(new Validator())->decode(str_repeat('[', 1000) . str_repeat(']', 1000));
    }

    public function testRejectsSchemaValidationFailure(): void
    {
        $this->expectException(ValueError::class);
        new ConfigurationJsonDecoder(new Validator())->decode('{"version":2}');
    }

    public function testRejectsUnknownProperty(): void
    {
        $this->expectException(ValueError::class);
        new ConfigurationJsonDecoder(new Validator())->decode('{"version":1,"unknown":true}');
    }

    public function testRejectsNonObjectJson(): void
    {
        $this->expectException(ValueError::class);
        new ConfigurationJsonDecoder(new Validator())->decode('[1,2,3]');
    }

    /** @return array<string, array{string}> */
    public static function objectArrayCases(): array
    {
        return [
            'root array' => ['[]'],
            'nested array' => ['{"version":1,"output":[]}'],
            'list object' => ['{"version":1,"paths":{}}'],
        ];
    }

    #[DataProvider('objectArrayCases')]
    #[CodeceptionDataProvider('objectArrayCases')]
    public function testRejectsWrongContainerType(string $json): void
    {
        $this->expectException(ValueError::class);
        new ConfigurationJsonDecoder(new Validator())->decode($json);
    }

    public function testRejectsInvalidJsonSyntax(): void
    {
        $this->expectException(ValueError::class);
        new ConfigurationJsonDecoder(new Validator())->decode('{invalid');
    }

    public function testRejectsJsonExceedingDecodeDepth(): void
    {
        $this->expectException(ValueError::class);
        new ConfigurationJsonDecoder(new Validator())->decode(str_repeat('[', 40) . str_repeat(']', 40));
    }
}
