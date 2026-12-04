<?php

declare(strict_types=1);

namespace Tests\Integration;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use FilesystemIterator;
use ItPack\DisenchantItCommand\Adapter\SourceReader;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\FindingInterface;
use ItPack\DisenchantItCommand\Command\Report\ResultFactory;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;
use ItPack\DisenchantItCommand\Command\Request\Request;
use ItPack\DisenchantItCommand\Command\UseCase\DetectionUseCase;
use ItPack\DisenchantItCommand\Factory\DisenchanterFactory;
use ItPack\DisenchantItCommand\Factory\ProductionSourceDiscovery;
use ItPack\DisenchantItCommand\Factory\ScopeConfigurationFactory;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\ConsoleProcess;
use Tests\Support\TestWiring;

final class DetectionEndToEndTest extends TestCase
{
    private string $root;

    private string $source;

    /**
     * @throws RandomException
     */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/detect-e2e-' . bin2hex(random_bytes(8));
        mkdir($this->root);
        mkdir($this->root . '/tests');
        mkdir($this->root . '/tests/fixture');
        $this->source = <<<'PHP'
            <?php
            class Example {
                public function first(): string { return 'private_detection_token'; }
                public function second(): string { return 'private_detection_token'; }
            }
            PHP;
        file_put_contents($this->root . '/tests/fixture/Example.php', $this->source);
    }

    protected function tearDown(): void
    {
        unlink($this->root . '/tests/fixture/Example.php');
        rmdir($this->root . '/tests/fixture');
        rmdir($this->root . '/tests');
        rmdir($this->root);
    }

    /**
     * @throws JsonException
     */
    public function testExplicitFixturePathIsDetectedWithoutLeakingOrWriting(): void
    {
        $result = $this->detect(['tests/fixture']);
        self::assertSame(Status::Success, $result->status);
        self::assertTrue($result->complete);
        self::assertNotEmpty($result->findings);
        self::assertSame([], $result->changes);
        $direct = json_encode($result, JSON_THROW_ON_ERROR);
        self::assertSame('tests/fixture/Example.php', $result->findings[0]->path);
        $this->assertPrivate($direct);

        [$exit, $stdout, $stderr] = $this->console('--format=json', 'tests/fixture');
        self::assertSame(0, $exit, $stderr);
        self::assertSame('', $stderr);
        $expected = json_decode($direct, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($expected);
        unset($expected['diagnostics']);
        self::assertSame($expected, json_decode($stdout, true, flags: JSON_THROW_ON_ERROR));
        $this->assertPrivate($stdout . $stderr);
        self::assertSame($this->source, file_get_contents($this->root . '/tests/fixture/Example.php'));
    }

    public function testThresholdAppliesToCandidatesPerFileAcrossBothEntryPoints(): void
    {
        $first = <<<'PHP'
            <?php
            class First {
                public function a(): string { return 'shared_private_token'; }
                public function b(): string { return 'shared_private_token'; }
                public function c(): string { return 'single_private_token'; }
            }
            PHP;
        $second = "<?php class Second { public function a(): string { return 'shared_private_token'; } }";
        $firstPath = $this->root . '/tests/fixture/Example.php';
        $secondPath = $this->root . '/tests/fixture/Second.php';
        $config = $this->root . '/settings.json';
        file_put_contents($firstPath, $first);
        file_put_contents($secondPath, $second);
        file_put_contents($config, '{"version":1,"minOccurrences":2}');

        try {
            $result = new DetectionUseCase(
                TestWiring::resolver(),
                ProductionSourceDiscovery::factory(),
                new SourceReader($this->root),
                new DisenchanterFactory(),
                $this->root,
                $this->root,
                new ResultFactory('json'),
                new ScopeConfigurationFactory(),
            )(new Request(CommandName::Detect, ['tests/fixture'], config: 'settings.json', format: 'json'));
            [$exit, $stdout, $stderr] = $this->console('--config=settings.json', '--format=json', 'tests/fixture');

            self::assertSame(Status::Success, $result->status);
            self::assertTrue($result->complete);
            self::assertSame(['files' => 2, 'findings' => 2], $result->counts);
            $expected = [
                ['path' => 'tests/fixture/Example.php', 'line' => 3, 'role' => 'unclassified'],
                ['path' => 'tests/fixture/Example.php', 'line' => 4, 'role' => 'unclassified'],
            ];
            self::assertSame(
                $expected,
                array_map(static fn (FindingInterface $finding): mixed => $finding->jsonSerialize(), $result->findings),
            );
            self::assertSame(0, $exit, $stderr);
            self::assertSame('', $stderr);
            $report = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($report);
            self::assertSame($expected, $report['findings']);
            self::assertStringNotContainsString('private_token', $stdout . $stderr);
            self::assertSame($first, file_get_contents($firstPath));
            self::assertSame($second, file_get_contents($secondPath));
        } finally {
            unlink($secondPath);
            unlink($config);
        }
    }

    public function testAnalyzedSourceIsNeverExecuted(): void
    {
        $marker = $this->root . '/executed';
        $source = <<<'PHP'
            <?php
            file_put_contents(__DIR__ . '/../../executed', 'executed');
            class Example { public function token(): string { return 'private_detection_token'; } }
            PHP;
        $file = $this->root . '/tests/fixture/Example.php';
        file_put_contents($file, $source);

        try {
            $result = $this->detect(['tests/fixture/Example.php']);
            self::assertSame(Status::Success, $result->status);
            self::assertNotEmpty($result->findings);
            self::assertFileDoesNotExist($marker);
            [$exit, $stdout, $stderr] = $this->console('--format=json', 'tests/fixture/Example.php');
            self::assertSame(0, $exit, $stderr);
            self::assertFileDoesNotExist($marker);
            $this->assertPrivate($stdout . $stderr);
            self::assertSame($source, file_get_contents($file));
        } finally {
            if (is_file($marker)) {
                unlink($marker);
            }
        }
    }

    public function testConfiguredExclusionFiltersDiscoveryForBothEntryPoints(): void
    {
        $excluded = $this->root . '/tests/fixture/Excluded.php';
        $config = $this->root . '/settings.json';
        $excludedSource = "<?php class Excluded { function value() { return 'excluded_private_token'; } }";
        file_put_contents($excluded, $excludedSource);
        file_put_contents($config, '{"version":1,"exclude":["tests/fixture/Excluded.php"]}');

        try {
            $result = new DetectionUseCase(
                TestWiring::resolver(),
                ProductionSourceDiscovery::factory(),
                new SourceReader($this->root),
                new DisenchanterFactory(),
                $this->root,
                $this->root,
                new ResultFactory('json'),
                new ScopeConfigurationFactory(),
            )(new Request(CommandName::Detect, ['tests/fixture'], config: 'settings.json', format: 'json'));
            [$exit, $stdout, $stderr] = $this->console('--config=settings.json', '--format=json', 'tests/fixture');

            self::assertSame(Status::Success, $result->status);
            self::assertTrue($result->complete);
            self::assertSame(['files' => 1, 'findings' => 2], $result->counts);
            $expected = $result->jsonSerialize();
            unset($expected['diagnostics']);
            self::assertSame(
                json_decode(json_encode($expected, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
                json_decode($stdout, true, flags: JSON_THROW_ON_ERROR),
            );
            self::assertSame(0, $exit, $stderr);
            self::assertSame('', $stderr);
            self::assertStringNotContainsString('excluded_private_token', $stdout . $stderr);
            $this->assertPrivate($stdout . $stderr);
            self::assertSame($this->source, file_get_contents($this->root . '/tests/fixture/Example.php'));
            self::assertSame($excludedSource, file_get_contents($excluded));
        } finally {
            unlink($excluded);
            unlink($config);
        }
    }

    public function testFindingLimitProducesIncompletePrivateResultForBothEntryPoints(): void
    {
        $config = $this->root . '/settings.json';
        file_put_contents($config, '{"version":1,"output":{"maxFindings":1}}');

        try {
            $result = new DetectionUseCase(
                TestWiring::resolver(),
                ProductionSourceDiscovery::factory(),
                new SourceReader($this->root),
                new DisenchanterFactory(),
                $this->root,
                $this->root,
                new ResultFactory('json'),
                new ScopeConfigurationFactory(),
            )(new Request(CommandName::Detect, ['tests/fixture'], config: 'settings.json', format: 'json'));
            [$exit, $stdout, $stderr] = $this->console('--config=settings.json', '--format=json', 'tests/fixture');

            self::assertSame(Status::Failed, $result->status);
            self::assertFalse($result->complete);
            self::assertCount(1, $result->diagnostics);
            self::assertSame(DiagnosticCode::ReportLimit, $result->diagnostics[0]->code);
            self::assertSame([], $result->findings);
            self::assertSame([], $result->changes);
            self::assertSame(3, $exit);
            $expected = $result->jsonSerialize();
            unset($expected['diagnostics']);
            self::assertSame(
                json_decode(json_encode($expected, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
                json_decode($stdout, true, flags: JSON_THROW_ON_ERROR),
            );
            self::assertSame(DiagnosticCode::ReportLimit->message() . "\n", $stderr);
            $this->assertPrivate($stdout . $stderr);
            self::assertStringNotContainsString('tests/fixture/Example.php', $stdout . $stderr);
            self::assertSame($this->source, file_get_contents($this->root . '/tests/fixture/Example.php'));
        } finally {
            unlink($config);
        }
    }

    public function testDetectionDoesNotAutoloadAnalyzedOrReferencedClasses(): void
    {
        $source = <<<'PHP'
            <?php
            class DetectionAutoloadTarget extends DetectionAutoloadParent {
                public function token(): string { return 'autoload_probe_token'; }
            }
            PHP;
        $file = $this->root . '/tests/fixture/Example.php';
        file_put_contents($file, $source);
        $attempts = [];
        $loader = static function (string $class) use (&$attempts): void {
            if (str_starts_with($class, 'DetectionAutoload')) {
                $attempts[] = $class;
            }
        };
        spl_autoload_register($loader, prepend: true);

        try {
            $result = $this->detect(['tests/fixture/Example.php']);
            self::assertSame(Status::Success, $result->status);
            self::assertCount(1, $result->findings);
            self::assertSame([], $attempts);
            self::assertFalse(class_exists('DetectionAutoloadTarget', false));
            self::assertFalse(class_exists('DetectionAutoloadParent', false));
            self::assertSame($source, file_get_contents($file));
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    /**
     * @param list<array{path: string, line: int, role: string}> $expected
     * @param list<string> $privateValues
     */
    #[DataProvider('literalCases')]
    #[CodeceptionDataProvider('literalCases')]
    public function testSdkDetectionBoundaries(string $source, array $expected, array $privateValues): void
    {
        $file = $this->root . '/tests/fixture/Example.php';
        file_put_contents($file, $source);

        $result = $this->detect(['tests/fixture/Example.php']);
        [$exit, $stdout, $stderr] = $this->console('--format=json', 'tests/fixture/Example.php');

        self::assertSame(Status::Success, $result->status);
        self::assertTrue($result->complete);
        $findings = array_map(static function (FindingInterface $finding): array {
            $serialized = $finding->jsonSerialize();
            self::assertIsArray($serialized);
            return $serialized;
        }, $result->findings);
        self::assertSame($expected, $findings);
        self::assertSame(0, $exit, $stderr);
        self::assertSame('', $stderr);
        $report = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertSame($expected, $report['findings']);
        self::assertSame([], $report['changes']);
        foreach ($privateValues as $value) {
            self::assertStringNotContainsString($value, $stdout . $stderr);
        }
        self::assertSame($source, file_get_contents($file));
    }

    /** @return array<string, array{string, list<array{path: string, line: int, role: string}>, list<string>}> */
    public static function literalCases(): array
    {
        $path = 'tests/fixture/Example.php';

        return [
            'classified string contexts' => [
                <<<'PHP'
                    <?php
                    class Example {
                        public function run($input): void {
                            $values = ['key_token' => 'value_token'];
                            $selected = $values['lookup_token'];
                            if ($input === 'comparison_token') {}
                            consume('function_token');
                            $this->consume('method_token');
                            new Widget('constructor_token');
                        }
                    }
                    PHP,
                [
                    ['path' => $path, 'line' => 4, 'role' => 'array_key_literal'],
                    ['path' => $path, 'line' => 4, 'role' => 'array_value_literal'],
                    ['path' => $path, 'line' => 5, 'role' => 'array_key'],
                    ['path' => $path, 'line' => 6, 'role' => 'comparison'],
                    ['path' => $path, 'line' => 7, 'role' => 'function_arg'],
                    ['path' => $path, 'line' => 8, 'role' => 'method_call_arg'],
                    ['path' => $path, 'line' => 9, 'role' => 'constructor_arg'],
                ],
                [
                    'key_token', 'value_token', 'lookup_token', 'comparison_token',
                    'function_token', 'method_token', 'constructor_token',
                ],
            ],
            'default candidate exclusions' => [
                <<<'PHP'
                    <?php
                    class Example {
                        public function run(): void {
                            throw new RuntimeException('exception_token');
                            sprintf('format_token');
                            $prose = 'not a token.';
                            $zero = 0;
                            $one = 1;
                            $meaningful = 'included_token';
                        }
                    }
                    PHP,
                [['path' => $path, 'line' => 9, 'role' => 'unclassified']],
                ['exception_token', 'format_token', 'not a token.', 'included_token'],
            ],
            'raw contextual numerics' => [
                <<<'PHP'
                    <?php
                    class Example {
                        public function run(): void {
                            $mask = 0x1F;
                            $timeout = 1_000_000;
                        }
                    }
                    PHP,
                [
                    ['path' => $path, 'line' => 4, 'role' => 'numeric_expression'],
                    ['path' => $path, 'line' => 5, 'role' => 'numeric_expression'],
                ],
                ['0x1F', '1_000_000'],
            ],
            'numeric naming contexts and nameless values' => [
                <<<'PHP'
                    <?php
                    class Example {
                        private int $timeout = 30000;
                        public function run($input): void {
                            $durationMs = 100;
                            if ($input === 37) {}
                            // seconds
                            $delay = 30;
                            $flag = 1;
                        }
                    }
                    PHP,
                [
                    ['path' => $path, 'line' => 3, 'role' => 'numeric_expression'],
                    ['path' => $path, 'line' => 5, 'role' => 'numeric_expression'],
                    ['path' => $path, 'line' => 8, 'role' => 'numeric_expression'],
                ],
                ['30000', '100', '37', '30'],
            ],
            'enum backing and existing constant excluded' => [
                <<<'PHP'
                    <?php
                    enum State: string {
                        case Active = 'active_token';
                        public function label(): string { return 'active_token'; }
                    }
                    class Example {
                        private const TOKEN = 'existing_token';
                        public function token(): string { return 'existing_token'; }
                    }
                    PHP,
                [
                    ['path' => $path, 'line' => 4, 'role' => 'unclassified'],
                    ['path' => $path, 'line' => 8, 'role' => 'unclassified'],
                ],
                ['active_token', 'existing_token'],
            ],
            'numeric enum backing and constant excluded' => [
                <<<'PHP'
                    <?php
                    enum State: int {
                        case Active = 0x1F;
                        public function mask(): void { $mask = 0x1F; }
                    }
                    class Example {
                        private const LIMIT = 1_000_000;
                        public function limit(): void { $limit = 1_000_000; }
                    }
                    PHP,
                [
                    ['path' => $path, 'line' => 4, 'role' => 'numeric_expression'],
                    ['path' => $path, 'line' => 8, 'role' => 'numeric_expression'],
                ],
                ['0x1F', '1_000_000'],
            ],
            'multiple classes' => [
                <<<'PHP'
                    <?php
                    class First {
                        public function token(): string { return 'shared_token'; }
                    }
                    class Second {
                        public function token(): string { return 'shared_token'; }
                    }
                    PHP,
                [
                    ['path' => $path, 'line' => 3, 'role' => 'unclassified'],
                    ['path' => $path, 'line' => 6, 'role' => 'unclassified'],
                ],
                ['shared_token'],
            ],
        ];
    }

    /**
     * @throws JsonException
     */
    public function testInvalidSourceFailsWithoutWritingOrLeaking(): void
    {
        $invalid = '<?php class Broken { private_detection_token ';
        file_put_contents($this->root . '/tests/fixture/Example.php', $invalid);
        $result = $this->detect(['tests/fixture/Example.php']);
        self::assertNotSame(Status::Success, $result->status);
        $this->assertPrivate(json_encode($result, JSON_THROW_ON_ERROR));
        [$exit, $stdout, $stderr] = $this->console('tests/fixture/Example.php');
        self::assertSame(3, $exit);
        self::assertSame("A source file could not be parsed.\n", $stderr);
        $this->assertPrivate($stdout . $stderr);
        self::assertSame($invalid, file_get_contents($this->root . '/tests/fixture/Example.php'));
    }

    /**
     * @throws JsonException
     */
    public function testMissingExplicitPathFailsWithoutWritingOrLeaking(): void
    {
        $result = $this->detect(['tests/fixture/Example.php', 'missing.php']);
        self::assertNotSame(Status::Success, $result->status);
        $this->assertPrivate(json_encode($result, JSON_THROW_ON_ERROR));
        [$exit, $stdout, $stderr] = $this->console('tests/fixture/Example.php', 'missing.php');
        self::assertSame(3, $exit);
        self::assertSame("A specified path is invalid or inaccessible.\n", $stderr);
        $this->assertPrivate($stdout . $stderr);
        self::assertSame($this->source, file_get_contents($this->root . '/tests/fixture/Example.php'));
    }

    /** @throws JsonException */
    public function testJsonParseFailureIsReadableAndPrivate(): void
    {
        $invalid = '<?php class Broken { private_detection_token ';
        file_put_contents($this->root . '/tests/fixture/Example.php', $invalid);
        $result = $this->detect(['tests/fixture/Example.php']);
        [$exit, $stdout, $stderr] = $this->console('--format=json', 'tests/fixture/Example.php');

        self::assertSame(3, $exit);
        $data = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame($result->status->value, $data['status']);
        self::assertSame('failed', $data['status']);
        self::assertFalse($data['complete']);
        self::assertSame([], $data['findings']);
        self::assertArrayNotHasKey('diagnostics', $data);
        self::assertSame("A source file could not be parsed.\n", $stderr);
        $this->assertPrivate($stdout . $stderr);
        self::assertStringNotContainsString('tests/fixture/Example.php', $stdout . $stderr);
        self::assertSame($invalid, file_get_contents($this->root . '/tests/fixture/Example.php'));
    }

    /** @throws JsonException */
    public function testJsonPathFailureIsReadableAndPrivate(): void
    {
        $missing = 'private-missing-path.php';
        $result = $this->detect(['tests/fixture/Example.php', $missing]);
        [$exit, $stdout, $stderr] = $this->console('--format=json', 'tests/fixture/Example.php', $missing);

        self::assertSame(3, $exit);
        $data = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame($result->status->value, $data['status']);
        self::assertSame('failed', $data['status']);
        self::assertSame("A specified path is invalid or inaccessible.\n", $stderr);
        $this->assertPrivate($stdout . $stderr);
        self::assertStringNotContainsString($missing, $stdout . $stderr);
        self::assertStringNotContainsString('tests/fixture/Example.php', $stdout . $stderr);
        self::assertSame($this->source, file_get_contents($this->root . '/tests/fixture/Example.php'));
    }

    /** @throws JsonException */
    public function testConsoleFormatOverridesConfiguration(): void
    {
        $config = $this->root . '/settings.json';
        file_put_contents($config, '{"version":1,"output":{"format":"text"}}');
        try {
            [$exit, $text, $stderr] = $this->console('--config=settings.json', '--format=text', 'tests/fixture');
            self::assertSame(0, $exit, $stderr);
            self::assertSame('', $stderr);
            self::assertStringContainsString('tests/fixture/Example.php', $text);
            $this->assertPrivate($text);

            [$exit, $json, $stderr] = $this->console('--config=settings.json', '--format=json', 'tests/fixture');
            self::assertSame(0, $exit, $stderr);
            self::assertSame('', $stderr);
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($data);
            self::assertSame('success', $data['status']);
            self::assertNotEmpty($data['findings']);
            $this->assertPrivate($json);
        } finally {
            unlink($config);
        }
    }

    public function testConfiguredJsonAndExplicitTextOverride(): void
    {
        $config = $this->root . '/settings.json';
        file_put_contents($config, '{"version":1,"output":{"format":"json"}}');
        try {
            [$exit, $json, $stderr] = $this->console('--config=settings.json', 'tests/fixture');
            self::assertSame(0, $exit, $stderr);
            self::assertSame('', $stderr);
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($data);
            self::assertSame('success', $data['status']);
            self::assertNotEmpty($data['findings']);
            $this->assertPrivate($json);

            [$exit, $text, $stderr] = $this->console('--config=settings.json', '--format=text', 'tests/fixture');
            self::assertSame(0, $exit, $stderr);
            self::assertSame('', $stderr);
            self::assertStringContainsString('detect: success', $text);
            self::assertStringContainsString('tests/fixture/Example.php', $text);
            $this->assertPrivate($text);
        } finally {
            unlink($config);
        }
    }

    public function testConfigurationResolutionFailureUsesRequestedFormatOrDefault(): void
    {
        $config = $this->root . '/settings.json';
        file_put_contents($config, '{"version":1,"output":{"format":"json"},"secret":"private_detection_token"}');
        try {
            [$exit, $text, $stderr] = $this->console('--config=settings.json', 'tests/fixture');
            self::assertSame(2, $exit);
            self::assertSame("detect: invalid\n", $text);
            self::assertSame("The configuration is invalid.\n", $stderr);
            $this->assertPrivate($text . $stderr);

            [$exit, $json, $stderr] = $this->console('--config=settings.json', '--format=json', 'tests/fixture');
            self::assertSame(2, $exit);
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($data);
            self::assertSame('invalid', $data['status']);
            self::assertSame("The configuration is invalid.\n", $stderr);
            $this->assertPrivate($json . $stderr);
        } finally {
            unlink($config);
        }
    }

    /** @throws JsonException */
    public function testExecutableScansItsOwnSourceWithoutModifyingIt(): void
    {
        $package = dirname(__DIR__, 2);
        $before = $this->sourceTree($package . '/src');
        self::assertNotEmpty($before);

        [$exit, $stdout, $stderr] = ConsoleProcess::run($package, 'detect', '--format=json', 'src');

        self::assertSame(0, $exit, $stderr);
        self::assertSame('', $stderr);
        $result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertSame('success', $result['status']);
        self::assertTrue($result['complete']);
        self::assertIsArray($result['counts']);
        $before
            |> array_keys(...)
            |> (
                static fn ($x): array => array_filter(
                    $x,
                    static fn (string $path): bool => str_ends_with($path, '.php'),
                )
            )
            |> count(...)
            |> (static fn ($x) => self::assertSame($x, $result['counts']['files']));
        self::assertSame([], $result['changes']);
        self::assertSame($before, $this->sourceTree($package . '/src'));
    }

    /** @return array<string, string> */
    private function sourceTree(string $directory): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            self::assertInstanceOf(SplFileInfo::class, $file);
            if ($file->isFile()) {
                $hash = hash_file('sha256', $file->getPathname());
                self::assertIsString($hash);
                $files[$file->getPathname()] = $hash;
            }
        }
        ksort($files);

        return $files;
    }

    /** @param list<string> $paths */
    private function detect(array $paths): ResultInterface
    {
        return new DetectionUseCase(
            TestWiring::resolver(),
            ProductionSourceDiscovery::factory(),
            new SourceReader($this->root),
            new DisenchanterFactory(),
            $this->root,
            $this->root,
            resultFactory: new ResultFactory(OutputFormat::DEFAULT),
            scopeConfigurationFactory: new ScopeConfigurationFactory(),
        )(new Request(CommandName::Detect, $paths));
    }

    /** @return array{int, string, string} */
    private function console(string ...$paths): array
    {
        return ConsoleProcess::run($this->root, 'detect', ...$paths);
    }

    private function assertPrivate(string $output): void
    {
        self::assertStringNotContainsString('private_detection_token', $output);
        self::assertStringNotContainsString($this->root, $output);
    }
}
