<?php

declare(strict_types=1);

namespace Tests\Integration;

use ItPack\DisenchantItCommand\Adapter\SourceReader;
use ItPack\DisenchantItCommand\Command\CommandName;
use ItPack\DisenchantItCommand\Command\DetectionUseCase;
use ItPack\DisenchantItCommand\Command\Request;
use ItPack\DisenchantItCommand\Command\Result;
use ItPack\DisenchantItCommand\Command\Status;
use ItPack\DisenchantItCommand\Factory\DisenchanterFactory;
use ItPack\DisenchantItCommand\Factory\ProductionSourceDiscovery;
use JsonException;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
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
        self::assertSame("DIC_PARSE_FAILED\n", $stderr);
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
        self::assertSame("DIC_PATH_INVALID\n", $stderr);
        $this->assertPrivate($stdout . $stderr);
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

    /** @param list<string> $paths */
    private function detect(array $paths): Result
    {
        return new DetectionUseCase(
            TestWiring::resolver(),
            ProductionSourceDiscovery::factory(),
            new SourceReader($this->root),
            new DisenchanterFactory(),
            $this->root,
            $this->root,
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
