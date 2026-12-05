<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Codeception\Attribute\DataProvider;
use ItPack\DisenchantItCommand\ValueObject\ConfigurationLimits;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConfigurationLimits::class)]
final class ConfigurationLimitsParityTest extends TestCase
{
    private const string SCHEMA_PATH = __DIR__ . '/../../../schema/configuration.schema.json';

    public function testPublishedSchemaDeclaresTheSharedLimits(): void
    {
        /** @var array<string, mixed> $schema */
        $schema = json_decode(
            (string) file_get_contents(self::SCHEMA_PATH),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        /** @var array<string, mixed> $properties */
        $properties = $schema['properties'];

        /** @var array<string, mixed> $minOccurrences */
        $minOccurrences = $properties['minOccurrences'];
        self::assertSame(ConfigurationLimits::MIN_OCCURRENCES_MIN, $minOccurrences['minimum']);
        self::assertSame(ConfigurationLimits::MIN_OCCURRENCES_MAX, $minOccurrences['maximum']);

        /** @var array<string, mixed> $output */
        $output = $properties['output'];
        /** @var array<string, mixed> $outputProperties */
        $outputProperties = $output['properties'];
        self::assertSame(
            ConfigurationLimits::MAX_FINDINGS_MIN,
            $this->bound($outputProperties, 'maxFindings', 'minimum'),
        );
        self::assertSame(
            ConfigurationLimits::MAX_FINDINGS_MAX,
            $this->bound($outputProperties, 'maxFindings', 'maximum'),
        );
        self::assertSame(
            ConfigurationLimits::MAX_REPORT_BYTES_MIN,
            $this->bound($outputProperties, 'maxReportBytes', 'minimum'),
        );
        self::assertSame(
            ConfigurationLimits::MAX_REPORT_BYTES_MAX,
            $this->bound($outputProperties, 'maxReportBytes', 'maximum'),
        );
        self::assertSame(
            ConfigurationLimits::MAX_DIAGNOSTICS_MIN,
            $this->bound($outputProperties, 'maxDiagnostics', 'minimum'),
        );
        self::assertSame(
            ConfigurationLimits::MAX_DIAGNOSTICS_MAX,
            $this->bound($outputProperties, 'maxDiagnostics', 'maximum'),
        );
        self::assertSame(
            ConfigurationLimits::MAX_RECORDER_EVENTS_MIN,
            $this->bound($outputProperties, 'maxRecorderEvents', 'minimum'),
        );
        self::assertSame(
            ConfigurationLimits::MAX_RECORDER_EVENTS_MAX,
            $this->bound($outputProperties, 'maxRecorderEvents', 'maximum'),
        );

        /** @var array<string, mixed> $semconv */
        $semconv = $properties['semconv'];
        /** @var array<string, mixed> $semconvProperties */
        $semconvProperties = $semconv['properties'];
        /** @var array<string, mixed> $semconvPathDefinition */
        $semconvPathDefinition = $semconvProperties['path'];
        /** @var array<int, array<string, mixed>> $semconvPath */
        $semconvPath = $semconvPathDefinition['anyOf'];
        self::assertSame(ConfigurationLimits::PATH_MAX_BYTES, $semconvPath[1]['maxLength']);

        /** @var array<string, mixed> $scope */
        $scope = $properties['scope'];
        /** @var array<string, mixed> $scopeProperties */
        $scopeProperties = $scope['properties'];
        self::assertSame(
            ConfigurationLimits::MAX_HEREDOC_BODY_CHARS,
            $this->bound($scopeProperties, 'maxHeredocBodyChars', 'maximum'),
        );
        self::assertSame(0, $this->bound($scopeProperties, 'maxHeredocBodyChars', 'minimum'));
    }

    /** @return array<string, array{0: string}> */
    public static function listLimitCases(): array
    {
        return [
            'paths maxItems and maxLength' => ['paths'],
            'exclude maxItems and maxLength' => ['exclude'],
        ];
    }

    #[DataProvider('listLimitCases')]
    public function testPublishedSchemaDeclaresListLimits(string $key): void
    {
        /** @var array<string, mixed> $schema */
        $schema = json_decode(
            (string) file_get_contents(self::SCHEMA_PATH),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        /** @var array<string, mixed> $properties */
        $properties = $schema['properties'];
        /** @var array<string, mixed> $list */
        $list = $properties[$key];
        /** @var array<string, mixed> $items */
        $items = $list['items'];
        self::assertSame(ConfigurationLimits::LIST_MAX_ITEMS, $list['maxItems'], $key);
        self::assertSame(ConfigurationLimits::PATH_MAX_BYTES, $items['maxLength'], $key);
    }

    /** @param array<string, mixed> $properties */
    private function bound(array $properties, string $field, string $key): mixed
    {
        /** @var array<string, mixed> $definition */
        $definition = $properties[$field];

        return $definition[$key];
    }
}
