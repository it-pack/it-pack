<?php

declare(strict_types=1);

namespace Tests\Integration;

use JsonException;
use PHPUnit\Framework\TestCase;
use Tests\Support\ConsoleProcess;

final class ConfiguredDiscoveryConsoleTest extends TestCase
{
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
                'source/b.php',
                'source',
                'source/a.php',
            );
            [$secondExit, $second, $secondError] = $this->console(
                $root,
                '--config=settings.json',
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
            self::assertSame("DIC_PATH_INVALID\n", $stderr);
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
            [$exit, $stdout, $stderr] = $this->console($root, '--config=settings.json');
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
            self::assertSame("DIC_PATH_INVALID\n", $stderr);

            [$exit, $stdout, $stderr] = $this->console(
                $root,
                '--config=settings.json',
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
