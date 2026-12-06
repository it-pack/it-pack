<?php

declare(strict_types=1);

namespace Tests\Integration;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ConsoleProcess;

final class ConfigurationBoundaryConsoleTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function unsupportedNamingSettings(): iterable
    {
        yield 'detect policy' => ['detect', '{"naming":{"prefix":"SECRET_"}}'];
        yield 'check policy' => ['check', '{"naming":{"prefix":"SECRET_"}}'];
        yield 'fix policy' => ['fix', '{"naming":{"prefix":"SECRET_"}}'];
        yield 'detect dictionary' => ['detect', '{"dictionary":{"private_token":"SECRET_NAME"}}'];
        yield 'check dictionary' => ['check', '{"dictionary":{"private_token":"SECRET_NAME"}}'];
        yield 'fix dictionary' => ['fix', '{"dictionary":{"private_token":"SECRET_NAME"}}'];
    }

    #[DataProvider('unsupportedNamingSettings')]
    #[CodeceptionDataProvider('unsupportedNamingSettings')]
    public function testUnsupportedNamingSettingsFailBeforeSourceChanges(string $command, string $setting): void
    {
        $root = sys_get_temp_dir() . '/config-naming-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php class Example { public function value(): string { return 'private_token'; } }";
        $config = '{"version":1,' . substr($setting, 1);
        file_put_contents($root . '/source.php', $source);
        file_put_contents($root . '/settings.json', $config);

        try {
            [$exit, $stdout, $stderr] = ConsoleProcess::run(
                $root,
                $command,
                '--config=settings.json',
                'source.php',
            );
            self::assertSame(2, $exit);
            self::assertSame("The configuration is invalid.\n", $stderr);
            self::assertStringNotContainsString('SECRET_', $stdout . $stderr);
            self::assertStringNotContainsString('private_token', $stdout . $stderr);
            self::assertSame($source, file_get_contents($root . '/source.php'));
            self::assertSame($config, file_get_contents($root . '/settings.json'));
        } finally {
            unlink($root . '/settings.json');
            unlink($root . '/source.php');
            rmdir($root);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function structuralConflicts(): iterable
    {
        yield 'paths object' => ['{"version":1,"paths":{},"exclude":["secret-exclusion"]}'];
        yield 'exclude object' => ['{"version":1,"paths":["source.php"],"exclude":{}}'];
        yield 'promotion array' => ['{"version":1,"paths":["source.php"],"promotion":[]}'];
        yield 'output array' => ['{"version":1,"paths":["source.php"],"output":[]}'];
    }

    #[DataProvider('structuralConflicts')]
    #[CodeceptionDataProvider('structuralConflicts')]
    public function testStructuralConflictsAreRejectedDespiteExplicitOverrides(string $config): void
    {
        $root = sys_get_temp_dir() . '/config-boundary-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php class Example { public function value(): string { return 'private_token'; } }";
        file_put_contents($root . '/source.php', $source);

        try {
            file_put_contents($root . '/settings.json', $config);
            [$exit, $stdout, $stderr] = ConsoleProcess::run(
                $root,
                'detect',
                '--config=settings.json',
                '--format=json',
                '--exclude=other.php',
                'source.php',
            );
            self::assertSame(2, $exit);
            self::assertSame("The configuration is invalid.\n", $stderr);
            $result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($result);
            self::assertSame('invalid', $result['status']);
            self::assertSame([], $result['findings']);
            self::assertStringNotContainsString($root, $stdout . $stderr);
            self::assertStringNotContainsString('secret-exclusion', $stdout . $stderr);
            self::assertStringNotContainsString('private_token', $stdout . $stderr);
            self::assertSame($source, file_get_contents($root . '/source.php'));
            self::assertSame($config, file_get_contents($root . '/settings.json'));
        } finally {
            unlink($root . '/settings.json');
            unlink($root . '/source.php');
            rmdir($root);
        }
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function pathBases(): iterable
    {
        yield 'file' => [[], 'config/file.php'];
        yield 'cli' => [['cli.php'], 'cli.php'];
    }

    /** @param list<string> $arguments */
    #[DataProvider('pathBases')]
    #[CodeceptionDataProvider('pathBases')]
    public function testFileAndCliPathsUseTheirRespectiveBases(array $arguments, string $expectedPath): void
    {
        $root = sys_get_temp_dir() . '/config-bases-' . bin2hex(random_bytes(8));
        mkdir($root);
        mkdir($root . '/config');
        $source = "<?php class Example { public function value(): string { return 'private_token'; } }";
        file_put_contents($root . '/config/file.php', $source);
        file_put_contents($root . '/cli.php', $source);
        $config = '{"version":1,"paths":["file.php"],"output":{"format":"json"}}';
        file_put_contents($root . '/config/settings.json', $config);

        try {
            [$exit, $stdout, $stderr] = ConsoleProcess::run(
                $root,
                'detect',
                '--config=config/settings.json',
                '--format=json',
                ...$arguments,
            );
            self::assertSame(0, $exit, $stderr);
            self::assertSame('', $stderr);
            $result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($result);
            self::assertIsArray($result['findings']);
            self::assertNotEmpty($result['findings']);
            foreach ($result['findings'] as $finding) {
                self::assertIsArray($finding);
                self::assertSame($expectedPath, $finding['path']);
            }
            self::assertStringNotContainsString($root, $stdout);
            self::assertStringNotContainsString('private_token', $stdout);
            self::assertSame($source, file_get_contents($root . '/config/file.php'));
            self::assertSame($source, file_get_contents($root . '/cli.php'));
            self::assertSame($config, file_get_contents($root . '/config/settings.json'));
        } finally {
            unlink($root . '/config/settings.json');
            unlink($root . '/config/file.php');
            unlink($root . '/cli.php');
            rmdir($root . '/config');
            rmdir($root);
        }
    }
}
