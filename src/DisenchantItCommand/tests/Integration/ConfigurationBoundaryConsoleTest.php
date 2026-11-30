<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Support\ConsoleProcess;

final class ConfigurationBoundaryConsoleTest extends TestCase
{
    public function testStructuralConflictsAreRejectedDespiteExplicitOverrides(): void
    {
        $root = sys_get_temp_dir() . '/config-boundary-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php class Example { public function value(): string { return 'private_token'; } }";
        file_put_contents($root . '/source.php', $source);

        try {
            foreach ([
                '{"version":1,"paths":{},"exclude":["secret-exclusion"]}',
                '{"version":1,"paths":["source.php"],"exclude":{}}',
                '{"version":1,"paths":["source.php"],"promotion":[]}',
                '{"version":1,"paths":["source.php"],"output":[]}',
            ] as $config) {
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
                self::assertSame("DIC_CONFIG_INVALID\n", $stderr);
                $result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
                self::assertIsArray($result);
                self::assertSame('invalid', $result['status']);
                self::assertSame([], $result['findings']);
                self::assertStringNotContainsString($root, $stdout . $stderr);
                self::assertStringNotContainsString('secret-exclusion', $stdout . $stderr);
                self::assertStringNotContainsString('private_token', $stdout . $stderr);
                self::assertSame($source, file_get_contents($root . '/source.php'));
                self::assertSame($config, file_get_contents($root . '/settings.json'));
            }
        } finally {
            unlink($root . '/settings.json');
            unlink($root . '/source.php');
            rmdir($root);
        }
    }

    public function testFileAndCliPathsUseTheirRespectiveBases(): void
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
            foreach ([
                [[], 'config/file.php'],
                [['cli.php'], 'cli.php'],
            ] as [$arguments, $expectedPath]) {
                [$exit, $stdout, $stderr] = ConsoleProcess::run(
                    $root,
                    'detect',
                    '--config=config/settings.json',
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
            }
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
