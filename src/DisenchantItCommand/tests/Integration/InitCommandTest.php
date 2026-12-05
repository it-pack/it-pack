<?php

declare(strict_types=1);

namespace Tests\Integration;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use ItPack\ConfigureIt\Core\ConfigurationDocumentFactory;
use ItPack\ConfigureIt\Core\ConfigurationPipeline;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ConsoleProcess;

final class InitCommandTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/disenchant-init-' . bin2hex(random_bytes(8));
        mkdir($this->root);
        mkdir($this->root . '/target');
    }

    protected function tearDown(): void
    {
        @unlink($this->root . '/disenchant.json');
        @unlink($this->root . '/target/disenchant.json');
        @unlink($this->root . '/link');
        rmdir($this->root . '/target');
        rmdir($this->root);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function destinations(): iterable
    {
        yield 'default cwd' => [[], ''];
        yield 'relative directory' => [['target'], '/target'];
    }

    /** @param list<string> $arguments */
    #[DataProvider('destinations')]
    #[CodeceptionDataProvider('destinations')]
    public function testCreatesValidConfiguration(array $arguments, string $suffix): void
    {
        [$exit, $output, $error] = ConsoleProcess::run($this->root, 'init', ...$arguments);
        self::assertSame(0, $exit, $error);
        self::assertSame("init: success\n", $output);
        $contents = file_get_contents($this->root . $suffix . '/disenchant.json');
        self::assertIsString($contents);
        self::assertSame([
            'version' => 1,
            'paths' => ['src'],
            'exclude' => [],
            'minOccurrences' => 1,
            'promotion' => ['fqcn' => false, 'flagSets' => true, 'backedEnums' => true],
            'output' => ['format' => 'text', 'includeSourceDetails' => false, 'maxFindings' => 10000,
                'maxReportBytes' => 10485760, 'maxDiagnostics' => 1000, 'maxRecorderEvents' => 10000],
            'verification' => ['syntax' => false],
            'semconv' => ['enabled' => false, 'path' => null],
        ], json_decode($contents, true));
        [$exit, , $error] = ConsoleProcess::run($this->root . $suffix, 'config:validate');
        self::assertSame(0, $exit, $error);
    }

    /** @return iterable<string, array{string, string}> */
    public static function formats(): iterable
    {
        yield 'text' => ['text', 'init: success'];
        yield 'json' => ['json', '"command":"init"'];
    }

    #[DataProvider('formats')]
    #[CodeceptionDataProvider('formats')]
    public function testOutputFormatOnSuccessAndFailure(string $format, string $expected): void
    {
        [$exit, $output, $error] = ConsoleProcess::run($this->root, 'init', '--format=' . $format);
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString($expected, $output);
        [$exit, $output, $error] = ConsoleProcess::run($this->root, 'init', '--format=' . $format);
        self::assertSame(3, $exit);
        self::assertStringContainsString($format === 'text' ? 'init: failed' : '"status":"failed"', $output);
        self::assertStringContainsString('The configuration could not be written.', $error);
    }

    public function testInvalidOutputFormatDoesNotCreateConfiguration(): void
    {
        [$exit, , $error] = ConsoleProcess::run($this->root, 'init', '--format=xml');
        self::assertSame(2, $exit);
        self::assertStringContainsString('Invalid command or options.', $error);
        self::assertFileDoesNotExist($this->root . '/disenchant.json');
    }

    public function testGeneratedConfigurationPathsAreRelativeToConfigurationFile(): void
    {
        $resolver = new ConfigurationResolver(
            new ConfigurationJsonDecoder(new Validator()),
            new ConfigurationDocumentFactory(),
            new ConfigurationPipeline(),
        );
        $environment = ['DISENCHANT_MIN_OCCURRENCES' => '3', 'DISENCHANT_VERIFY_SYNTAX' => 'true'];
        $defaults = $resolver->resolve($this->root, null, $environment);
        [$exit, , $error] = ConsoleProcess::run($this->root, 'init', 'target');
        self::assertSame(0, $exit, $error);
        $generated = $resolver->resolve($this->root, 'target/disenchant.json', $environment);
        self::assertSame([$this->root . '/src'], $defaults['values']['paths']);
        self::assertSame([$this->root . '/target/src'], $generated['values']['paths']);
        $defaults['values']['paths'] = $generated['values']['paths'];
        self::assertSame($defaults['values'], $generated['values']);
        self::assertSame('file', $generated['origins']['paths']);
    }

    public function testAbsoluteDirectory(): void
    {
        $root = realpath($this->root);
        self::assertIsString($root);
        [$exit, , $error] = ConsoleProcess::run($root, 'init', $root . '/target');
        self::assertSame(0, $exit, $error);
        self::assertFileExists($root . '/target/disenchant.json');
    }

    public function testExistingFileIsNeverOverwritten(): void
    {
        file_put_contents($this->root . '/disenchant.json', 'original');
        [$exit, , $error] = ConsoleProcess::run($this->root, 'init');
        self::assertSame(3, $exit);
        self::assertStringContainsString('The configuration could not be written.', $error);
        self::assertSame('original', file_get_contents($this->root . '/disenchant.json'));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidDirectories(): iterable
    {
        yield 'missing' => ['missing'];
        yield 'symlink' => ['link'];
        yield 'symlink with dot' => ['link/.'];
        yield 'symlink component' => ['link/..'];
    }

    #[DataProvider('invalidDirectories')]
    #[CodeceptionDataProvider('invalidDirectories')]
    public function testInvalidDirectoriesAreRejected(string $directory): void
    {
        symlink($this->root . '/target', $this->root . '/link');
        [$exit, , $error] = ConsoleProcess::run($this->root, 'init', $directory);
        self::assertSame(2, $exit);
        self::assertStringContainsString('A specified path is invalid or inaccessible.', $error);
        self::assertFileDoesNotExist($this->root . '/disenchant.json');
        self::assertFileDoesNotExist($this->root . '/target/disenchant.json');
    }

    public function testDanglingConfigurationSymlinkIsNotFollowed(): void
    {
        symlink($this->root . '/target/missing', $this->root . '/disenchant.json');
        [$exit, , $error] = ConsoleProcess::run($this->root, 'init');
        self::assertSame(3, $exit);
        self::assertStringContainsString('The configuration could not be written.', $error);
        self::assertTrue(is_link($this->root . '/disenchant.json'));
        self::assertFileDoesNotExist($this->root . '/target/missing');
    }
}
