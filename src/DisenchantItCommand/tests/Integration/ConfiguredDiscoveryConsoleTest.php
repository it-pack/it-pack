<?php

declare(strict_types=1);

namespace Tests\Integration;

use JsonException;
use PHPUnit\Framework\TestCase;
use Tests\Support\ConsoleProcess;

final class ConfiguredDiscoveryConsoleTest extends TestCase
{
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
