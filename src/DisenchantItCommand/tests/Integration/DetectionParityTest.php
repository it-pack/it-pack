<?php

declare(strict_types=1);

namespace Tests\Integration;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use ItPack\ConfigureIt\Core\ConfigurationDocumentFactory;
use ItPack\ConfigureIt\Core\ConfigurationPipeline;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use ItPack\DisenchantItCommand\Adapter\SourceReader;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\FindingInterface;
use ItPack\DisenchantItCommand\Command\Report\ResultFactory;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\Request;
use ItPack\DisenchantItCommand\Command\UseCase\DetectionUseCase;
use ItPack\DisenchantItCommand\Contract\SourceLimits;
use ItPack\DisenchantItCommand\Factory\DisenchanterFactory;
use ItPack\DisenchantItCommand\Factory\ProductionSourceDiscovery;
use ItPack\DisenchantItCommand\Factory\ScopeConfigurationFactory;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ConsoleProcess;

final class DetectionParityTest extends TestCase
{
    public function testFindingsFollowSourceOrderRatherThanLiteralGrouping(): void
    {
        $root = sys_get_temp_dir() . '/report-lines-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = <<<'PHP'
            <?php
            class Example {
                public function first(): string { return 'private_first'; }
                public function second(): string { return 'private_second'; }
                public function third(): string { return 'private_first'; }
            }
            PHP;
        file_put_contents($root . '/example.php', $source);

        try {
            $result = new DetectionUseCase(
                new ConfigurationResolver(
                    new ConfigurationJsonDecoder(new Validator()),
                    new ConfigurationDocumentFactory(),
                    new ConfigurationPipeline(),
                ),
                ProductionSourceDiscovery::factory(),
                new SourceReader($root),
                new DisenchanterFactory(),
                $root,
                $root,
                new ResultFactory('json'),
                new ScopeConfigurationFactory(),
            )(new Request(CommandName::Detect, ['example.php'], format: 'json'));
            [$exit, $stdout, $stderr] = ConsoleProcess::run($root, 'detect', '--format=json', 'example.php');

            self::assertSame(Status::Success, $result->status);
            self::assertSame(
                [3, 4, 5],
                array_map(
                    static fn (FindingInterface $finding): ?int => $finding->line,
                    $result->findings,
                ),
            );
            self::assertSame(0, $exit);
            self::assertSame('', $stderr);
            $report = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($report);
            self::assertSame(
                array_map(static fn (FindingInterface $finding): mixed => $finding->jsonSerialize(), $result->findings),
                $report['findings'],
            );
            self::assertStringNotContainsString('private_first', $stdout . $stderr);
            self::assertStringNotContainsString('private_second', $stdout . $stderr);
            self::assertSame($source, file_get_contents($root . '/example.php'));
        } finally {
            unlink($root . '/example.php');
            rmdir($root);
        }
    }

    public function testReportsHaveStableOrderAndEquivalentTextAndJson(): void
    {
        $root = sys_get_temp_dir() . '/report-order-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php\nclass Example {\n public function value(): string { return 'private_token'; }\n}";
        file_put_contents($root . '/z.php', $source);
        file_put_contents($root . '/a.php', $source);

        try {
            [$exit, $json, $stderr] = ConsoleProcess::run($root, 'detect', '--format=json', 'z.php', 'a.php');
            self::assertSame(0, $exit);
            self::assertSame('', $stderr);
            $report = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([
                'version' => 1,
                'command' => 'detect',
                'status' => 'success',
                'complete' => true,
                'counts' => ['files' => 2, 'findings' => 2],
                'findings' => [
                    ['path' => 'a.php', 'line' => 3, 'role' => 'unclassified'],
                    ['path' => 'z.php', 'line' => 3, 'role' => 'unclassified'],
                ],
                'changes' => [],
                'verification' => 'not_attempted',
                'application' => 'not_attempted',
            ], $report);
            [$repeatExit, $repeat, $repeatError] = ConsoleProcess::run(
                $root,
                'detect',
                '--format=json',
                'a.php',
                'z.php',
            );
            self::assertSame(0, $repeatExit);
            self::assertSame('', $repeatError);
            self::assertSame($json, $repeat);

            [$textExit, $text, $textError] = ConsoleProcess::run($root, 'detect', '--format=text', 'z.php', 'a.php');
            self::assertSame(0, $textExit);
            self::assertSame('', $textError);
            self::assertSame(
                "detect: success\nfiles: 2\nfindings: 2\n"
                . "{\"path\":\"a.php\",\"line\":3,\"role\":\"unclassified\"}\n"
                . "{\"path\":\"z.php\",\"line\":3,\"role\":\"unclassified\"}\n",
                $text,
            );
            self::assertStringNotContainsString('private_token', $json . $text);
            self::assertStringNotContainsString($root, $json . $text);
            self::assertSame($source, file_get_contents($root . '/a.php'));
            self::assertSame($source, file_get_contents($root . '/z.php'));
        } finally {
            unlink($root . '/a.php');
            unlink($root . '/z.php');
            rmdir($root);
        }
    }

    #[DataProvider('scenarios')]
    #[CodeceptionDataProvider('scenarios')]
    public function testRealDetectionMatchesConsole(string $secondSource, Status $status, ?DiagnosticCode $code): void
    {
        $root = sys_get_temp_dir() . '/detection-parity-' . bin2hex(random_bytes(8));
        mkdir($root);
        $firstSource = "<?php class Example { public function value(): string { return 'private_token'; } }";
        file_put_contents($root . '/a.php', $firstSource);
        file_put_contents($root . '/b.php', $secondSource);

        try {
            $request = new Request(CommandName::Detect, ['a.php', 'b.php'], format: 'json');
            $result = new DetectionUseCase(
                new ConfigurationResolver(
                    new ConfigurationJsonDecoder(new Validator()),
                    new ConfigurationDocumentFactory(),
                    new ConfigurationPipeline(),
                ),
                ProductionSourceDiscovery::factory(),
                new SourceReader($root),
                new DisenchanterFactory(),
                $root,
                $root,
                new ResultFactory('json'),
                new ScopeConfigurationFactory(),
            )($request);
            [$exit, $stdout, $stderr] = ConsoleProcess::run($root, 'detect', '--format=json', 'a.php', 'b.php');

            self::assertSame($status, $result->status);
            self::assertSame($status === Status::Success, $result->complete);
            self::assertSame($code, $result->diagnostics[0]->code ?? null);
            self::assertCount($code instanceof DiagnosticCode ? 1 : 0, $result->diagnostics);
            self::assertSame($status === Status::Success ? 0 : 3, $exit);
            self::assertSame($code instanceof DiagnosticCode ? $code->message() . "\n" : '', $stderr);

            $expected = $result->jsonSerialize();
            unset($expected['diagnostics']);
            self::assertSame(
                json_decode(json_encode($expected, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
                json_decode($stdout, true, flags: JSON_THROW_ON_ERROR),
            );
            if ($status === Status::Success) {
                self::assertNotEmpty($result->findings);
                self::assertSame(2, $result->counts['files']);
            } else {
                self::assertSame([], $result->findings);
            }
            self::assertSame([], $result->changes);
            self::assertStringNotContainsString('private_token', $stdout . $stderr);
            self::assertStringNotContainsString($root, $stdout . $stderr);
            self::assertSame($firstSource, file_get_contents($root . '/a.php'));
            self::assertSame($secondSource, file_get_contents($root . '/b.php'));
        } finally {
            unlink($root . '/a.php');
            unlink($root . '/b.php');
            rmdir($root);
        }
    }

    /** @return iterable<string, array{string, Status, ?DiagnosticCode}> */
    public static function scenarios(): iterable
    {
        yield 'successful detection' => [
            "<?php class Other { public function value(): string { return 'another_token'; } }",
            Status::Success,
            null,
        ];
        yield 'later parse failure' => [
            '<?php class Broken { function x( {', Status::Failed, DiagnosticCode::ParseFailed,
        ];
        yield 'input limit' => [
            str_repeat('x', SourceLimits::DEFAULT_MAX_FILE_BYTES + 1),
            Status::Failed,
            DiagnosticCode::InputLimit,
        ];
    }
}
