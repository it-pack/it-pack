<?php

declare(strict_types=1);

namespace Tests\Integration;

use ItPack\DisenchantItCommand\Contract\SourceLimits;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ConsoleProcess;

final class ConfiguredDiscoveryConsoleTest extends TestCase
{
    #[DataProvider('scopeCommands')]
    #[\Codeception\Attribute\DataProvider('scopeCommands')]
    public function testConfiguredLiteralExclusionAffectsDetectionCheckAndFix(string $command): void
    {
        $root = sys_get_temp_dir() . '/configured-scope-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php\nclass Example {\n public function value(): string { return 'private_token'; }\n}\n";
        file_put_contents($root . '/a.php', $source);
        file_put_contents(
            $root . '/settings.json',
            '{"version":1,"paths":["a.php"],"scope":{"excludeLiteralValues":["private_token"]},'
                . '"output":{"format":"json"}}',
        );
        try {
            [$exit, $stdout, $stderr] = ConsoleProcess::run($root, $command, '--config=settings.json');
            self::assertSame(0, $exit, $command . ': ' . $stderr . $stdout);
            $result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($result);
            self::assertSame([], $result['findings']);
            self::assertSame([], $result['changes']);
            self::assertStringNotContainsString('private_token', $stdout . $stderr);
            self::assertSame($source, file_get_contents($root . '/a.php'));
        } finally {
            unlink($root . '/settings.json');
            unlink($root . '/a.php');
            rmdir($root);
        }
    }

    /** @return array<string, array{string}> */
    public static function scopeCommands(): array
    {
        return ['detect' => ['detect'], 'check' => ['check'], 'fix' => ['fix']];
    }

    /** @throws JsonException */
    #[DataProvider('pathModes')]
    #[\Codeception\Attribute\DataProvider('pathModes')]
    public function testExecutableResolvesPathsFromEachInvocationDirectory(bool $explicitFirst): void
    {
        $root = sys_get_temp_dir() . '/discovery-cwd-' . bin2hex(random_bytes(8));
        mkdir($root);
        mkdir($root . '/project');
        mkdir($root . '/project/source');
        $source = "<?php class Example { public function value(): string { return 'private_token'; } }";
        $config = '{"version":1,"paths":["source"],"output":{"format":"json"}}';
        file_put_contents($root . '/project/source/a.php', $source);
        file_put_contents($root . '/project/settings.json', $config);

        try {
            $baseline = null;
            $explanation = null;
            foreach ([
                [$root, '--config=project/settings.json', 'project/source/a.php'],
                [$root . '/project', '--config=settings.json', 'source/a.php'],
            ] as [$cwd, $configOption, $expectedPath]) {
                [$exit, $stdout, $stderr] = ConsoleProcess::run($cwd, 'config:explain', $configOption, '--format=json');
                self::assertSame(0, $exit, $stderr);
                self::assertSame('', $stderr);
                $resolved = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
                self::assertIsArray($resolved);
                if ($explanation === null) {
                    $explanation = $resolved;
                } else {
                    self::assertSame($explanation, $resolved);
                }
                self::assertStringNotContainsString($root, $stdout);

                $pathModes = $explicitFirst ? [[$expectedPath], []] : [[], [$expectedPath]];
                foreach ($pathModes as $paths) {
                    [$exit, $stdout, $stderr] = $this->console($cwd, $configOption, '--format=json', ...$paths);
                    self::assertSame(0, $exit, $stderr);
                    self::assertSame('', $stderr);
                    $result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
                    self::assertIsArray($result);
                    self::assertSame('success', $result['status']);
                    self::assertTrue($result['complete']);
                    self::assertIsArray($result['counts']);
                    self::assertSame(1, $result['counts']['files']);
                    self::assertIsArray($result['findings']);
                    self::assertNotEmpty($result['findings']);
                    foreach ($result['findings'] as $index => $finding) {
                        self::assertIsArray($finding);
                        self::assertSame($expectedPath, $finding['path']);
                        $finding['path'] = 'source/a.php';
                        $result['findings'][$index] = $finding;
                    }
                    if ($baseline === null) {
                        $baseline = $result;
                    } else {
                        self::assertSame($baseline, $result);
                    }
                    self::assertSame([], $result['changes']);
                    self::assertStringNotContainsString('private_token', $stdout);
                    self::assertStringNotContainsString($root, $stdout);
                }
            }
            self::assertSame($source, file_get_contents($root . '/project/source/a.php'));
            self::assertSame($config, file_get_contents($root . '/project/settings.json'));
        } finally {
            unlink($root . '/project/source/a.php');
            unlink($root . '/project/settings.json');
            rmdir($root . '/project/source');
            rmdir($root . '/project');
            rmdir($root);
        }
    }

    /** @return array<string, array{bool}> */
    public static function pathModes(): array
    {
        return ['configured path first' => [false], 'explicit path first' => [true]];
    }

    /** @param list<string> $paths @throws JsonException */
    #[DataProvider('discoveryFailures')]
    #[\Codeception\Attribute\DataProvider('discoveryFailures')]
    public function testExecutableReportsDiscoveryFailuresWithoutPartialResultsOrWrites(
        array $paths,
        string $code,
    ): void {
        $root = sys_get_temp_dir() . '/discovery-failures-' . bin2hex(random_bytes(8));
        mkdir($root);
        mkdir($root . '/empty');
        $source = "<?php class Example { public function value(): string { return 'private_token'; } }";
        $oversized = str_repeat('x', SourceLimits::DEFAULT_MAX_FILE_BYTES + 1);
        file_put_contents($root . '/valid.php', $source);
        file_put_contents($root . '/large.php', $oversized);
        file_put_contents($root . '/other.txt', 'private_token');

        try {
            [$exit, $stdout, $stderr] = $this->console($root, '--format=json', ...$paths);
            self::assertSame(3, $exit);
            self::assertSame($code . "\n", $stderr);
            $result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($result);
            self::assertSame('failed', $result['status']);
            self::assertFalse($result['complete']);
            self::assertSame([], $result['findings']);
            self::assertSame([], $result['changes']);
            self::assertStringNotContainsString('private_token', $stdout . $stderr);
            self::assertStringNotContainsString($root, $stdout . $stderr);
            self::assertSame($source, file_get_contents($root . '/valid.php'));
            self::assertSame($oversized, file_get_contents($root . '/large.php'));
            self::assertSame('private_token', file_get_contents($root . '/other.txt'));
        } finally {
            unlink($root . '/valid.php');
            unlink($root . '/large.php');
            unlink($root . '/other.txt');
            rmdir($root . '/empty');
            rmdir($root);
        }
    }

    /** @return array<string, array{list<string>, string}> */
    public static function discoveryFailures(): array
    {
        return [
            'empty directory' => [['empty'], 'No source files were found.'],
            'missing file' => [['valid.php', 'missing.php'], 'A specified path is invalid or inaccessible.'],
            'non PHP file' => [['valid.php', 'other.txt'], 'A specified path is invalid or inaccessible.'],
            'oversized file' => [['valid.php', 'large.php'], 'The input exceeds the allowed limit.'],
        ];
    }

    /** @throws JsonException */
    public function testExecutableDiscoveryIsDeterministicForOverlappingReorderedPaths(): void
    {
        $root = sys_get_temp_dir() . '/discovery-order-' . bin2hex(random_bytes(8));
        mkdir($root);
        mkdir($root . '/source');
        $source = "<?php class Example { public function value(): string { return 'private_token'; } }";
        file_put_contents($root . '/source/b.php', $source);
        file_put_contents($root . '/source/a.php', $source);
        file_put_contents($root . '/source/ignored.php', $source);
        $config = '{"version":1,"exclude":["source/ignored.php"],"output":{"format":"json"}}';
        file_put_contents($root . '/settings.json', $config);

        try {
            [$firstExit, $first, $firstError] = $this->console(
                $root,
                '--config=settings.json',
                '--format=json',
                'source/b.php',
                'source',
                'source/a.php',
            );
            [$secondExit, $second, $secondError] = $this->console(
                $root,
                '--config=settings.json',
                '--format=json',
                'source/a.php',
                'source/b.php',
                'source',
            );
            self::assertSame(0, $firstExit, $firstError);
            self::assertSame(0, $secondExit, $secondError);
            self::assertSame('', $firstError);
            self::assertSame('', $secondError);
            $result = json_decode($first, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($result);
            self::assertSame($result, json_decode($second, true, flags: JSON_THROW_ON_ERROR));
            self::assertIsArray($result['counts']);
            self::assertSame(2, $result['counts']['files']);
            self::assertIsArray($result['findings']);
            self::assertSame(['source/a.php', 'source/b.php'], array_column($result['findings'], 'path'));
            self::assertSame([], $result['changes']);
            self::assertStringNotContainsString('private_token', $first . $second);
            self::assertStringNotContainsString($root, $first . $second);
            self::assertSame($config, file_get_contents($root . '/settings.json'));
            foreach (['a.php', 'b.php', 'ignored.php'] as $file) {
                self::assertSame($source, file_get_contents($root . '/source/' . $file));
            }
        } finally {
            unlink($root . '/settings.json');
            unlink($root . '/source/a.php');
            unlink($root . '/source/b.php');
            unlink($root . '/source/ignored.php');
            rmdir($root . '/source');
            rmdir($root);
        }
    }

    /** @throws JsonException */
    public function testExecutableRejectsExplicitSymlinkWithoutWriting(): void
    {
        $root = sys_get_temp_dir() . '/discovery-link-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php class Example { public function value(): string { return 'private_token'; } }";
        file_put_contents($root . '/source.php', $source);
        symlink('source.php', $root . '/link.php');

        try {
            [$exit, $stdout, $stderr] = $this->console($root, '--format=json', 'source.php', 'link.php');
            self::assertSame(3, $exit);
            $result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($result);
            self::assertSame('failed', $result['status']);
            self::assertFalse($result['complete']);
            self::assertSame([], $result['findings']);
            self::assertSame([], $result['changes']);
            self::assertSame("A specified path is invalid or inaccessible.\n", $stderr);
            self::assertStringNotContainsString('private_token', $stdout . $stderr);
            self::assertStringNotContainsString($root, $stdout . $stderr);
            self::assertSame($source, file_get_contents($root . '/source.php'));
            self::assertTrue(is_link($root . '/link.php'));
            self::assertSame('source.php', readlink($root . '/link.php'));
        } finally {
            unlink($root . '/link.php');
            unlink($root . '/source.php');
            rmdir($root);
        }
    }

    /** @throws JsonException */
    public function testConfiguredExclusionAndExplicitOverridesAreAppliedWithoutWrites(): void
    {
        $root = sys_get_temp_dir() . '/configured-discovery-' . bin2hex(random_bytes(8));
        mkdir($root);
        mkdir($root . '/source');
        $source = "<?php class Example { public function value(): string { return 'private_token'; } }";
        file_put_contents($root . '/source/a.php', $source);
        file_put_contents($root . '/source/b.php', $source);
        file_put_contents($root . '/settings.json', '{"version":1,"paths":["source"],'
            . '"exclude":["source/b.php"],"output":{"format":"json"}}');

        try {
            [$exit, $stdout, $stderr] = $this->console($root, '--config=settings.json', '--format=json');
            self::assertSame(0, $exit, $stderr);
            self::assertSame('', $stderr);
            $result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($result);
            self::assertIsArray($result['counts']);
            self::assertSame(1, $result['counts']['files']);
            self::assertIsArray($result['findings']);
            self::assertNotEmpty($result['findings']);
            foreach ($result['findings'] as $finding) {
                self::assertIsArray($finding);
                self::assertSame('source/a.php', $finding['path']);
            }

            [$exit, $stdout, $stderr] = $this->console($root, '--config=settings.json', 'source/b.php');
            self::assertSame(3, $exit);
            self::assertSame("A specified path is invalid or inaccessible.\n", $stderr);

            [$exit, $stdout, $stderr] = $this->console(
                $root,
                '--config=settings.json',
                '--format=json',
                '--exclude=source/a.php',
                'source/b.php',
            );
            self::assertSame(0, $exit, $stderr);
            self::assertSame('', $stderr);
            $result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($result);
            self::assertIsArray($result['counts']);
            self::assertSame(1, $result['counts']['files']);
            self::assertIsArray($result['findings']);
            self::assertNotEmpty($result['findings']);
            foreach ($result['findings'] as $finding) {
                self::assertIsArray($finding);
                self::assertSame('source/b.php', $finding['path']);
            }
            self::assertStringNotContainsString('private_token', $stdout);
            self::assertStringNotContainsString($root, $stdout);
            self::assertSame($source, file_get_contents($root . '/source/a.php'));
            self::assertSame($source, file_get_contents($root . '/source/b.php'));
        } finally {
            unlink($root . '/settings.json');
            unlink($root . '/source/a.php');
            unlink($root . '/source/b.php');
            rmdir($root . '/source');
            rmdir($root);
        }
    }

    /** @return array{int, string, string} */
    private function console(string $root, string ...$arguments): array
    {
        return ConsoleProcess::run($root, 'detect', ...$arguments);
    }
}
