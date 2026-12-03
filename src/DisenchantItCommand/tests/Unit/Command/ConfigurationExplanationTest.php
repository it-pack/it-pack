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
}
