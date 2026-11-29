<?php

declare(strict_types=1);

namespace Tests\Integration;

use ItPack\ConfigureIt\Core\ConfigurationDocumentFactory;
use ItPack\ConfigureIt\Core\ConfigurationPipeline;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use ItPack\DisenchantItCommand\Adapter\FinderDiscoveryFilesystem;
use ItPack\DisenchantItCommand\Adapter\RootBoundSourceDiscovery;
use ItPack\DisenchantItCommand\Adapter\SourceReader;
use ItPack\DisenchantItCommand\Command\CommandName;
use ItPack\DisenchantItCommand\Command\DetectionUseCase;
use ItPack\DisenchantItCommand\Command\Request;
use ItPack\DisenchantItCommand\Command\Result;
use ItPack\DisenchantItCommand\Command\Status;
use ItPack\DisenchantItCommand\Contract\ResolvedSourceDiscoveryInterface;
use ItPack\DisenchantItCommand\Core\ResolvedSourceDiscovery;
use ItPack\DisenchantItCommand\Core\SourceDiscovery;
use ItPack\DisenchantItCommand\Factory\DisenchanterFactory;
use ItPack\DisenchantItCommand\Factory\ResolvedSourceDiscoveryFactory;
use JsonSchema\Validator;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use Symfony\Component\Finder\Finder;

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
     * @throws \JsonException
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
     * @throws \JsonException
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
        self::assertSame("DIC_PARSE_FAILED\n", $stderr);
        $this->assertPrivate($stdout . $stderr);
        self::assertSame($invalid, file_get_contents($this->root . '/tests/fixture/Example.php'));
    }

    /**
     * @throws \JsonException
     */
    public function testMissingExplicitPathFailsWithoutWritingOrLeaking(): void
    {
        $result = $this->detect(['tests/fixture/Example.php', 'missing.php']);
        self::assertNotSame(Status::Success, $result->status);
        $this->assertPrivate(json_encode($result, JSON_THROW_ON_ERROR));
        [$exit, $stdout, $stderr] = $this->console('tests/fixture/Example.php', 'missing.php');
        self::assertSame(3, $exit);
        self::assertSame("DIC_PATH_INVALID\n", $stderr);
        $this->assertPrivate($stdout . $stderr);
        self::assertSame($this->source, file_get_contents($this->root . '/tests/fixture/Example.php'));
    }

    /** @throws \JsonException */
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

    /** @param list<string> $paths */
    private function detect(array $paths): Result
    {
        return new DetectionUseCase(
            new ConfigurationResolver(new ConfigurationJsonDecoder(new Validator()), new ConfigurationDocumentFactory(), new ConfigurationPipeline()),
            new ResolvedSourceDiscoveryFactory(static fn (string $root, int $files, int $bytes, int $total, int $entries): ResolvedSourceDiscoveryInterface => new RootBoundSourceDiscovery($root, new ResolvedSourceDiscovery(new SourceDiscovery(new FinderDiscoveryFilesystem($root, static fn (): Finder => new Finder()), $files, $bytes, $total, $entries)))),
            new SourceReader($this->root),
            new DisenchanterFactory(),
            $this->root,
            $this->root,
        )(new Request(CommandName::Detect, $paths));
    }

    /** @return array{int, string, string} */
    private function console(string ...$paths): array
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../../bin/disenchant', 'detect', ...array_values($paths)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            [],
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertIsString($stdout);
        self::assertIsString($stderr);

        return [proc_close($process), $stdout, $stderr];
    }

    private function assertPrivate(string $output): void
    {
        self::assertStringNotContainsString('private_detection_token', $output);
        self::assertStringNotContainsString($this->root, $output);
    }
}
