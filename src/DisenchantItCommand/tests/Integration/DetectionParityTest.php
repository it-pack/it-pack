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
use ItPack\DisenchantItCommand\Command\Report\ResultFactory;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\Request;
use ItPack\DisenchantItCommand\Command\UseCase\DetectionUseCase;
use ItPack\DisenchantItCommand\Contract\SourceLimits;
use ItPack\DisenchantItCommand\Factory\DisenchanterFactory;
use ItPack\DisenchantItCommand\Factory\ProductionSourceDiscovery;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ConsoleProcess;

final class DetectionParityTest extends TestCase
{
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
            )($request);
            [$exit, $stdout, $stderr] = ConsoleProcess::run($root, 'detect', '--format=json', 'a.php', 'b.php');

            self::assertSame($status, $result->status);
            self::assertSame($status === Status::Success, $result->complete);
            self::assertSame($code, $result->diagnostics[0]->code ?? null);
            self::assertCount($code === null ? 0 : 1, $result->diagnostics);
            self::assertSame($status === Status::Success ? 0 : 3, $exit);
            self::assertSame($code === null ? '' : $code->message() . "\n", $stderr);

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
