<?php

declare(strict_types=1);

namespace Tests\Integration;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use ItPack\DisenchantItCommand\Command\ConfigurationExplanation;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ConfigurationResolverTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/disenchant-config-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        $files = glob($this->directory . '/*');
        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testDefaultsEnvironmentAndExplicitCli(): void
    {
        $result = new ConfigurationResolver()->resolve($this->directory, null, ['DISENCHANT_MIN_OCCURRENCES' => '3', 'DISENCHANT_VERIFY_SYNTAX' => 'false'], [], []);
        self::assertSame([], $result['values']['paths']);
        self::assertSame([], $result['values']['exclude']);
        self::assertSame(3, $result['values']['minOccurrences']);
        self::assertSame('cli', $result['origins']['paths']);
        self::assertSame('environment', $result['origins']['verification.syntax']);
        self::assertSame('default', $result['origins']['output.format']);
    }

    public function testExplanationRedactsPaths(): void
    {
        $result = new ConfigurationResolver()->resolve($this->directory, null, paths: ['secret-value']);
        $json = json_encode(new ConfigurationExplanation($result['values'], $result['origins']), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('secret-value', $json);
        self::assertStringNotContainsString($this->directory, $json);
        self::assertStringContainsString('"origin":"cli"', $json);
    }

    public function testExplicitMissingFileFailsWithoutOpening(): void
    {
        $this->expectException(RuntimeException::class);
        new ConfigurationResolver()->resolve($this->directory, 'missing.json');
    }

    public function testDiscoveredFileFailsWithoutParsing(): void
    {
        file_put_contents($this->directory . '/disenchant.json', '{"version":1}');
        $this->expectException(RuntimeException::class);
        new ConfigurationResolver()->resolve($this->directory, null);
    }

    public function testDiscoveredDanglingSymlinkFails(): void
    {
        symlink('missing.json', $this->directory . '/disenchant.json');
        $this->expectException(RuntimeException::class);
        new ConfigurationResolver()->resolve($this->directory, null);
    }

    public function testDiscoveredFifoIsRejectedWithoutOpening(): void
    {
        if (!function_exists('posix_mkfifo')) {
            self::markTestSkipped('POSIX FIFO support unavailable.');
        }
        self::assertTrue(posix_mkfifo($this->directory . '/disenchant.json', 0o600));
        $this->expectException(RuntimeException::class);
        new ConfigurationResolver()->resolve($this->directory, null);
    }

    public function testPhpConfigurationIsNeverExecuted(): void
    {
        file_put_contents($this->directory . '/config.php', '<?php file_put_contents("' . $this->directory . '/executed", "bad");');
        try {
            new ConfigurationResolver()->resolve($this->directory, 'config.php');
            self::fail('Expected rejection.');
        } catch (RuntimeException) {
            self::assertFileDoesNotExist($this->directory . '/executed');
        }
    }

    public function testEnvironmentNewlineFails(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ConfigurationResolver()->resolve($this->directory, null, ['DISENCHANT_VERIFY_SYNTAX' => "true\nOTHER=1"]);
    }

    public function testExecutableExplainFailsClosedWithoutSecureDiscovery(): void
    {
        [$exit, $output, $error] = $this->execute('config:explain');
        self::assertSame(3, $exit);
        self::assertStringContainsString('DIC_INTERNAL', $error);
        self::assertStringContainsString('"complete":false', $output);
        self::assertStringNotContainsString($this->directory, $output);
    }

    public function testExecutableRejectsDiscoveredFileWithoutLeakingPayload(): void
    {
        file_put_contents($this->directory . '/disenchant.json', '{"version":1,"secret-payload":42}');
        [$exit, $output, $error] = $this->execute('config:validate');
        self::assertSame(3, $exit);
        self::assertStringContainsString('DIC_INTERNAL', $error);
        self::assertStringNotContainsString('secret-payload', $output . $error);
    }

    /** @return array{int, string, string} */
    private function execute(string $command): array
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/../../bin/disenchant', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->directory, []);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        self::assertIsString($output);
        self::assertIsString($error);

        return [$exit, $output, $error];
    }
}
