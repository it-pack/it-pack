<?php

declare(strict_types=1);

namespace Tests\Integration;

use FilesystemIterator;
use ItPack\DisenchantItCommand\Adapter\SourceReader;
use ItPack\DisenchantItCommand\Command\Report\ResultFactory;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;
use ItPack\DisenchantItCommand\Command\Request\Request;
use ItPack\DisenchantItCommand\Command\UseCase\DetectionUseCase;
use ItPack\DisenchantItCommand\Factory\DisenchanterFactory;
use ItPack\DisenchantItCommand\Factory\ProductionSourceDiscovery;
use JsonException;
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
