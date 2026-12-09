<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\Report\ConfigurationExplanation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConfigurationExplanation::class)]
final class ConfigurationExplanationTest extends TestCase
{
    public function testExplanationSerializesVisibleValues(): void
    {
        $explanation = new ConfigurationExplanation(
            ['minOccurrences' => 3, 'output' => ['format' => 'json']],
            ['minOccurrences' => 'cli', 'output.format' => 'cli'],
        );
        $data = $explanation->jsonSerialize();
        self::assertSame(3, $data['minOccurrences']['value']);
        self::assertSame('json', $data['output.format']['value']);
        self::assertSame('cli', $data['minOccurrences']['origin']);
    }

    public function testExplanationRedactsNonVisibleValues(): void
    {
        $explanation = new ConfigurationExplanation(
            ['semconv' => ['path' => '/secret/path']],
            ['semconv.path' => 'default'],
        );
        $data = $explanation->jsonSerialize();
        self::assertSame('[redacted]', $data['semconv.path']['value']);
    }

    public function testExplanationRejectsInvalidOrigin(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ConfigurationExplanation(
            ['version' => 1],
            ['version' => 'bogus'],
        );
    }

    public function testExplanationDefaultOrigin(): void
    {
        $explanation = new ConfigurationExplanation(
            ['version' => 1],
            [],
        );
        $data = $explanation->jsonSerialize();
        self::assertSame('default', $data['version']['origin']);
    }

    public function testExplanationProjectsDiagnosticAndRecorderLimits(): void
    {
        $explanation = new ConfigurationExplanation(
            ['output' => ['maxDiagnostics' => 5, 'maxRecorderEvents' => 42]],
            ['output.maxDiagnostics' => 'file', 'output.maxRecorderEvents' => 'cli'],
        );
        $data = $explanation->jsonSerialize();
        self::assertSame(['value' => 5, 'origin' => 'file'], $data['output.maxDiagnostics']);
        self::assertSame(['value' => 42, 'origin' => 'cli'], $data['output.maxRecorderEvents']);
    }

    public function testNamingAndDictionaryProjectionDoesNotExposeSensitiveData(): void
    {
        $explanation = new ConfigurationExplanation(
            ['naming' => ['prefix' => 'PRIVATE_PREFIX', 'suffix' => '', 'casing' => 'upper_snake'],
                'dictionary' => ['private.key' => 'PRIVATE_VALUE']],
            ['naming.prefix' => 'file', 'naming.suffix' => 'file', 'naming.casing' => 'file',
                'dictionary.d_707269766174652e6b6579' => 'file'],
        );
        $data = $explanation->jsonSerialize();
        self::assertSame(['value' => '[redacted]', 'origin' => 'file'], $data['naming.prefix']);
        self::assertSame(['value' => '[redacted]', 'origin' => 'file'], $data['naming.suffix']);
        self::assertSame(['value' => 'upper_snake', 'origin' => 'file'], $data['naming.casing']);
        self::assertSame(['value' => '[redacted]', 'origin' => 'file'], $data['dictionary']);
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('PRIVATE_PREFIX', $json);
        self::assertStringNotContainsString('private.key', $json);
        self::assertStringNotContainsString('PRIVATE_VALUE', $json);
        self::assertStringNotContainsString('707269766174652e6b6579', $json);
    }

    public function testNamingAndDictionaryPresenceAndInvalidCasing(): void
    {
        $omitted = new ConfigurationExplanation([], []);
        self::assertSame(['value' => null, 'origin' => 'default'], $omitted->jsonSerialize()['dictionary']);
        self::assertSame(['value' => null, 'origin' => 'default'], $omitted->jsonSerialize()['naming.prefix']);
        $present = new ConfigurationExplanation(
            ['dictionary' => [], 'naming' => ['casing' => 'PRIVATE_CASING']],
            ['dictionary' => 'file', 'naming.casing' => 'file'],
        );
        self::assertSame(['value' => '[redacted]', 'origin' => 'file'], $present->jsonSerialize()['dictionary']);
        self::assertSame(['value' => '[redacted]', 'origin' => 'file'], $present->jsonSerialize()['naming.casing']);
    }
}
