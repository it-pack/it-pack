<?php

declare(strict_types=1);

namespace Tests\Integration;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use FilesystemIterator;
use InvalidArgumentException;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use ItPack\DisenchantItCommand\Core\ResolvedSourceDiscovery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Tests\Support\TestWiring;

final class PhaseTwoGateTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/phase-two-' . bin2hex(random_bytes(8));
        mkdir($this->root);
        mkdir($this->root . '/config');
        mkdir($this->root . '/config/src');
        mkdir($this->root . '/config/src/skip');
        mkdir($this->root . '/elsewhere');
        file_put_contents($this->root . '/config/src/a.php', '<?php // a');
        file_put_contents($this->root . '/config/src/b.php', '<?php // b');
        file_put_contents($this->root . '/config/src/skip/c.php', '<?php // c');
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            self::assertInstanceOf(SplFileInfo::class, $entry);
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testFileConfigurationProducesSameInputsFromDifferentInvocationDirectories(): void
    {
        $config = $this->root . '/config/settings.json';
        file_put_contents($config, '{"version":1,"paths":["src","src/a.php"],"exclude":["src/skip"]}');
        $resolver = $this->resolver();
        $discovery = $this->discovery($this->root);
        $first = $resolver->resolve($this->root, $config);
        $second = $resolver->resolve($this->root . '/elsewhere', $config);

        self::assertSame($first, $second);
        $expected = ['config/src/a.php', 'config/src/b.php'];
        self::assertSame($expected, $discovery->discover($first, $this->root, $this->root, $this->root . '/config'));
        self::assertSame(
            $expected,
            $discovery->discover($second, $this->root, $this->root . '/elsewhere', $this->root . '/config'),
        );
    }

    public function testInvalidConfigurationAndDiscoveryLeaveSourceUntouched(): void
    {
        $source = $this->root . '/config/src/a.php';
        $original = file_get_contents($source);
        $config = $this->root . '/config/settings.json';
        file_put_contents($config, '{"version":1,"paths":["../outside"]}');
        try {
            $this->resolver()->resolve($this->root, $config);
            self::fail('Invalid configuration was accepted.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            self::assertSame('Invalid configuration.', $invalidArgumentException->getMessage());
        }
        self::assertSame($original, file_get_contents($source));

        file_put_contents($config, '{"version":1,"paths":["src/a.php","missing.php"]}');
        $configuration = $this->resolver()->resolve($this->root, $config);
        $discovery = $this->discovery($this->root);
        try {
            $discovery->discover($configuration, $this->root, $this->root, $this->root . '/config');
            self::fail('Invalid discovery was accepted.');
        } catch (RuntimeException $runtimeException) {
            self::assertNotSame('', $runtimeException->getMessage());
        }
        self::assertSame($original, file_get_contents($source));
    }

    /** @return iterable<string, array{string}> */
    public static function formats(): iterable
    {
        yield 'text' => ['text'];
        yield 'json' => ['json'];
    }

    #[DataProvider('formats')]
    #[CodeceptionDataProvider('formats')]
    public function testExplainRedactsFilePathsInBothFormats(string $format): void
    {
        $config = $this->root . '/config/settings.json';
        file_put_contents($config, '{"version":1,"paths":["file-secret"],"exclude":["exclude-secret"],'
            . '"semconv":{"path":"registry-secret.php"}}');
        $process = proc_open(
            [
                PHP_BINARY,
                __DIR__ . '/../../bin/disenchant',
                'config:explain',
                '--config=' . $config,
                '--format=' . $format,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            ['DISENCHANT_MIN_OCCURRENCES' => '7'],
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process));
        self::assertIsString($output);
        self::assertSame('', $error);
        foreach ([$this->root, 'file-secret', 'exclude-secret', 'registry-secret'] as $secret) {
            self::assertStringNotContainsString($secret, $output);
        }
        self::assertStringContainsString('[redacted]', $output);
        self::assertStringContainsString('file', $output);
        if ($format === 'json') {
            $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($result);
            self::assertIsArray($result['configuration']);
            self::assertSame(['value' => 7, 'origin' => 'environment'], $result['configuration']['minOccurrences']);
            self::assertSame(['value' => 'json', 'origin' => 'cli'], $result['configuration']['output.format']);
            self::assertSame(['value' => '[redacted]', 'origin' => 'file'], $result['configuration']['paths']);
            self::assertSame(['value' => '[redacted]', 'origin' => 'file'], $result['configuration']['exclude']);
            self::assertSame(
                ['value' => '[redacted]', 'origin' => 'file'],
                $result['configuration']['semconv.path'],
            );
        } else {
            self::assertStringContainsString('minOccurrences: 7 (environment)', $output);
            self::assertStringContainsString('output.format: "text" (cli)', $output);
            self::assertStringContainsString('paths: "[redacted]" (file)', $output);
            self::assertStringContainsString('exclude: "[redacted]" (file)', $output);
            self::assertStringContainsString('semconv.path: "[redacted]" (file)', $output);
        }
    }

    private function resolver(): ConfigurationResolver
    {
        return TestWiring::resolver();
    }

    private function discovery(string $root): ResolvedSourceDiscovery
    {
        return TestWiring::discovery($root);
    }
}
