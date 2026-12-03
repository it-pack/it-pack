<?php

declare(strict_types=1);

namespace Tests\Integration;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\Support\ConsoleProcess;

final class DetectionReportSchemaTest extends TestCase
{
    #[DataProvider('reports')]
    #[CodeceptionDataProvider('reports')]
    public function testSubprocessReportMatchesSchema(string $source, string $path, int $expectedExit): void
    {
        $root = sys_get_temp_dir() . '/detect-schema-' . bin2hex(random_bytes(8));
        mkdir($root);
        file_put_contents($root . '/Example.php', $source);

        try {
            [$exit, $stdout, $stderr] = ConsoleProcess::run($root, 'detect', '--format=json', $path);
            self::assertSame($expectedExit, $exit, $stderr);
            self::assertSame($expectedExit === 0, $stderr === '');
            $report = json_decode($stdout, flags: JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $report);
            $invalidReport = clone $report;
            $invalidReport->command = 'fix';
            $schemaJson = file_get_contents(__DIR__ . '/../../schema/detection-report.schema.json');
            self::assertIsString($schemaJson);
            $schema = json_decode($schemaJson, flags: JSON_THROW_ON_ERROR);
            $validator = new Validator();
            self::assertSame(Validator::ERROR_NONE, $validator->validate($report, $schema));
            self::assertInstanceOf(stdClass::class, $report);
            self::assertIsArray($report->findings);
            if ($expectedExit === 0) {
                self::assertTrue($report->complete);
                self::assertInstanceOf(stdClass::class, $report->counts);
                self::assertSame(count($report->findings), $report->counts->findings);
                self::assertSame(1, $report->counts->files);
            } else {
                self::assertFalse($report->complete);
                self::assertSame([], $report->findings);
            }
            self::assertObjectNotHasProperty('diagnostics', $report);

            self::assertNotSame(Validator::ERROR_NONE, new Validator()->validate($invalidReport, $schema));
        } finally {
            unlink($root . '/Example.php');
            rmdir($root);
        }
    }

    /** @return array<string, array{string, string, int}> */
    public static function reports(): array
    {
        return [
            'success with findings' => [
                "<?php class Example { public function token() { return 'example_token'; } }",
                'Example.php',
                0,
            ],
            'success without findings' => ['<?php class Example {}', 'Example.php', 0],
            'parse failure' => ['<?php class Broken {', 'Example.php', 3],
            'missing path' => ['<?php', 'missing.php', 3],
        ];
    }
}
