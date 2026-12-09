<?php

declare(strict_types=1);

namespace Tests\Integration;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ConsoleProcess;

#[CoversNothing]
final class CheckFixConsoleTest extends TestCase
{
    private const string SOURCE = "<?php\n"
        . "class Example\n"
        . "{\n"
        . "    public function value(): string\n"
        . "    {\n"
        . "        return \"magic_value\";\n"
        . "    }\n"
        . "}\n";

    /**
     * A single-line class body has no safe line-based insertion point.
     */
    private const string UNSAFE_INSERTION_SOURCE =
        '<?php class Example { public function value(): string { return "magic_value"; } }';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/disenchant-checkfix-' . bin2hex(random_bytes(8));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    public function testCheckAndDryRunDoNotWriteAndMatchFix(): void
    {
        $this->writeSource();
        [$checkExit, $checkOut, $checkErr] = ConsoleProcess::run($this->root, 'check', 'sample.php');
        self::assertSame(1, $checkExit, $checkErr);
        self::assertStringContainsString('check: success', $checkOut);
        self::assertStringContainsString('changes: 1', $checkOut);
        self::assertSame(self::SOURCE, file_get_contents($this->root . '/sample.php'));
        self::assertSame([], $this->extraFiles());

        [$dryExit, $dryOut, $dryErr] = ConsoleProcess::run($this->root, 'fix', '--dry-run', 'sample.php');
        self::assertSame(1, $dryExit, $dryErr);
        self::assertStringContainsString('fix: success', $dryOut);
        self::assertStringContainsString('changes: 1', $dryOut);
        self::assertStringContainsString('applied: 0', $dryOut);
        self::assertSame(self::SOURCE, file_get_contents($this->root . '/sample.php'));
        self::assertSame([], $this->extraFiles());
    }

    public function testFixThenSecondFixAndCheckAreClean(): void
    {
        $this->writeSource();
        [$fixExit, $fixOut, $fixErr] = ConsoleProcess::run($this->root, 'fix', 'sample.php');
        self::assertSame(0, $fixExit, $fixErr);
        self::assertStringContainsString('fix: success', $fixOut);
        self::assertStringContainsString('applied: 1', $fixOut);
        $fixed = file_get_contents($this->root . '/sample.php');
        self::assertIsString($fixed);
        self::assertNotSame(self::SOURCE, $fixed);
        self::assertStringContainsString('const', $fixed);

        [$secondExit, $secondOut, $secondErr] = ConsoleProcess::run($this->root, 'fix', 'sample.php');
        self::assertSame(0, $secondExit, $secondErr);
        self::assertStringContainsString('changes: 0', $secondOut);
        self::assertStringContainsString('applied: 0', $secondOut);
        self::assertSame($fixed, file_get_contents($this->root . '/sample.php'));

        [$checkExit, $checkOut, $checkErr] = ConsoleProcess::run($this->root, 'check', 'sample.php');
        self::assertSame(0, $checkExit, $checkErr);
        self::assertStringContainsString('changes: 0', $checkOut);
    }

    /** @return iterable<string, array{list<string>, bool}> */
    public static function unsupportedRegistryModes(): iterable
    {
        yield 'check malformed' => [['check'], true];
        yield 'dry run malformed' => [['fix', '--dry-run'], true];
        yield 'fix malformed' => [['fix'], true];
    }

    /** @param list<string> $arguments */
    #[DataProvider('unsupportedRegistryModes')]
    #[CodeceptionDataProvider('unsupportedRegistryModes')]
    public function testEnabledRegistryFailsClosedWithoutWriting(array $arguments, bool $existing): void
    {
        $this->writeSource();
        $registry = $this->root . '/registry.php';
        $original = "<?php\n// secret registry content\n";
        if ($existing) {
            file_put_contents($registry, $original);
        }
        file_put_contents(
            $this->root . '/disenchant.json',
            '{"version":1,"semconv":{"enabled":true,"path":"registry.php"}}',
        );

        [$exit, $output, $error] = ConsoleProcess::run(
            $this->root,
            ...[...$arguments, '--config=disenchant.json', 'sample.php'],
        );

        self::assertSame(3, $exit);
        self::assertStringNotContainsString('secret registry content', $output . $error);
        self::assertSame(self::SOURCE, file_get_contents($this->root . '/sample.php'));
        if ($existing) {
            self::assertSame($original, file_get_contents($registry));
        } else {
            self::assertFileDoesNotExist($registry);
        }
        self::assertSame([], glob($this->root . '/.disenchant-*'));
    }

    public function testExistingRegistryIsPlannedAndAppliedWithSources(): void
    {
        $this->writeSource();
        $registry = $this->root . '/registry.php';
        $original = "<?php\nnamespace Generated;\ninterface SemConv {}\n";
        file_put_contents($registry, $original);
        file_put_contents(
            $this->root . '/disenchant.json',
            '{"version":1,"semconv":{"enabled":true,"path":"registry.php"}}',
        );

        [$exit, $output, $error] = ConsoleProcess::run(
            $this->root,
            'check',
            '--config=disenchant.json',
            'sample.php',
        );
        self::assertSame(1, $exit, $error);
        self::assertStringContainsString('changes: 2', $output);
        self::assertSame($original, file_get_contents($registry));
        self::assertSame(self::SOURCE, file_get_contents($this->root . '/sample.php'));

        [$exit, $output, $error] = ConsoleProcess::run(
            $this->root,
            'fix',
            '--config=disenchant.json',
            'sample.php',
        );
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('applied: 2', $output);
        self::assertStringContainsString('MAGIC_VALUE', (string) file_get_contents($registry));
        self::assertStringContainsString(
            '\\Generated\\SemConv::MAGIC_VALUE',
            (string) file_get_contents($this->root . '/sample.php'),
        );

        [$exit, $output, $error] = ConsoleProcess::run(
            $this->root,
            'check',
            '--config=disenchant.json',
            'sample.php',
        );
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('changes: 0', $output);
    }

    public function testMissingRegistryIsCreatedOnlyByFix(): void
    {
        $this->writeSource();
        $registry = $this->root . '/registry.php';
        file_put_contents(
            $this->root . '/disenchant.json',
            '{"version":1,"semconv":{"enabled":true,"path":"registry.php"}}',
        );
        [$exit, $output, $error] = ConsoleProcess::run(
            $this->root,
            'fix',
            '--dry-run',
            '--config=disenchant.json',
            'sample.php',
        );
        self::assertSame(1, $exit, $error);
        self::assertStringContainsString('changes: 2', $output);
        self::assertFileDoesNotExist($registry);
        self::assertSame(self::SOURCE, file_get_contents($this->root . '/sample.php'));

        [$exit, $output, $error] = ConsoleProcess::run(
            $this->root,
            'fix',
            '--config=disenchant.json',
            'sample.php',
        );
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('applied: 2', $output);
        self::assertStringContainsString('MAGIC_VALUE', (string) file_get_contents($registry));
        self::assertSame(0o666 & ~umask(), fileperms($registry) & 0o777);
        [$exit, $output, $error] = ConsoleProcess::run($this->root, 'check', '--config=disenchant.json', '.');
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('changes: 0', $output);
    }

    public function testRegistryCollisionPreventsEveryWrite(): void
    {
        $this->writeSource();
        $registry = $this->root . '/registry.php';
        $original = "<?php\nnamespace Generated;\ninterface SemConv { public const string MAGIC_VALUE = 'other'; }\n";
        file_put_contents($registry, $original);
        file_put_contents(
            $this->root . '/disenchant.json',
            '{"version":1,"semconv":{"enabled":true,"path":"registry.php"}}',
        );
        [$exit] = ConsoleProcess::run($this->root, 'fix', '--config=disenchant.json', 'sample.php');
        self::assertSame(3, $exit);
        self::assertSame($original, file_get_contents($registry));
        self::assertSame(self::SOURCE, file_get_contents($this->root . '/sample.php'));
        self::assertSame([], glob($this->root . '/.disenchant-*'));
    }

    public function testRegistryAccumulatesAcrossFilesBeforeApplication(): void
    {
        $this->writeSource();
        $second = str_replace(['Example', 'magic_value'], ['Second', 'other_value'], self::SOURCE);
        file_put_contents($this->root . '/second.php', $second);
        file_put_contents(
            $this->root . '/disenchant.json',
            '{"version":1,"semconv":{"enabled":true,"path":"registry.php"}}',
        );
        [$exit, $output, $error] = ConsoleProcess::run(
            $this->root,
            'fix',
            '--config=disenchant.json',
            'second.php',
            'sample.php',
        );
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('applied: 3', $output);
        $registry = (string) file_get_contents($this->root . '/registry.php');
        self::assertStringContainsString('MAGIC_VALUE', $registry);
        self::assertStringContainsString('OTHER_VALUE', $registry);
        self::assertStringContainsString(
            '\\Generated\\SemConv::MAGIC_VALUE',
            (string) file_get_contents($this->root . '/sample.php'),
        );
        self::assertStringContainsString(
            '\\Generated\\SemConv::OTHER_VALUE',
            (string) file_get_contents($this->root . '/second.php'),
        );
    }

    public function testRegistrySymlinkIsRejectedWithoutWriting(): void
    {
        $this->writeSource();
        $target = $this->root . '/target.txt';
        file_put_contents($target, 'untouched');
        symlink($target, $this->root . '/registry.php');
        file_put_contents(
            $this->root . '/disenchant.json',
            '{"version":1,"semconv":{"enabled":true,"path":"registry.php"}}',
        );
        [$exit] = ConsoleProcess::run($this->root, 'fix', '--config=disenchant.json', 'sample.php');
        self::assertSame(3, $exit);
        self::assertSame('untouched', file_get_contents($target));
        self::assertSame(self::SOURCE, file_get_contents($this->root . '/sample.php'));
    }

    public function testUnsafeInsertionBlocksFixWithSyntaxVerificationEnabled(): void
    {
        file_put_contents($this->root . '/disenchant.json', '{"version":1,"verification":{"syntax":true}}');
        file_put_contents($this->root . '/sample.php', self::UNSAFE_INSERTION_SOURCE);
        [$exit, $output, $error] = ConsoleProcess::run(
            $this->root,
            'fix',
            '--config=disenchant.json',
            'sample.php',
        );
        self::assertSame(3, $exit, $error);
        self::assertStringContainsString('fix: failed', $output);
        self::assertSame(self::UNSAFE_INSERTION_SOURCE, file_get_contents($this->root . '/sample.php'));
        self::assertSame("The changes could not be planned.\n", $error);
    }

    public function testFixDefaultModeRejectsUnsafeInsertion(): void
    {
        file_put_contents($this->root . '/sample.php', self::UNSAFE_INSERTION_SOURCE);
        [$exit, $output, $error] = ConsoleProcess::run(
            $this->root,
            'fix',
            'sample.php',
        );
        self::assertSame(3, $exit, $error);
        self::assertStringContainsString('fix: failed', $output);
        self::assertSame(self::UNSAFE_INSERTION_SOURCE, file_get_contents($this->root . '/sample.php'));
        self::assertSame([], $this->extraFiles());
    }

    /** @return iterable<string, array{list<string>}> */
    public static function collisionModes(): iterable
    {
        yield 'check' => [['check']];
        yield 'dry run' => [['fix', '--dry-run']];
    }

    /** @param list<string> $arguments */
    #[DataProvider('collisionModes')]
    #[CodeceptionDataProvider('collisionModes')]
    public function testMixedNameCollisionIsPrivateAndReadOnly(array $arguments): void
    {
        $source = <<<'PHP'
            <?php
            class PrivateCollisionClass {
                public function value(string $name): void {
                    str_starts_with($name, '/');
                    str_contains($name, '://');
                }
            }
            PHP;
        file_put_contents($this->root . '/sample.php', $source);

        [$exit, $output, $error] = ConsoleProcess::run($this->root, ...[...$arguments, 'sample.php']);

        self::assertSame(3, $exit);
        self::assertStringContainsString('failed', $output);
        self::assertSame("The changes would produce conflicting names or values.\n", $error);
        self::assertStringNotContainsString('PrivateCollisionClass', $output . $error);
        self::assertStringNotContainsString('FUNCTION_ARG_SEPARATOR', $output . $error);
        self::assertStringNotContainsString('://', $output . $error);
        self::assertStringNotContainsString($this->root, $output . $error);
        self::assertSame($source, file_get_contents($this->root . '/sample.php'));
        self::assertSame([], $this->extraFiles());
    }

    public function testSyntaxVerificationPassesForValidProposedContent(): void
    {
        file_put_contents($this->root . '/disenchant.json', '{"version":1,"verification":{"syntax":true}}');
        $this->writeSource();
        [$exit, $output, $error] = ConsoleProcess::run(
            $this->root,
            'check',
            '--config=disenchant.json',
            'sample.php',
        );
        self::assertSame(1, $exit, $error);
        self::assertStringContainsString('check: success', $output);
        self::assertStringContainsString('changes: 1', $output);
        self::assertSame(self::SOURCE, file_get_contents($this->root . '/sample.php'));
    }

    /** @return iterable<string, array{list<string>, ?bool}> */
    public static function unsafeInsertionModes(): iterable
    {
        yield 'check default' => [['check'], null];
        yield 'fix default' => [['fix'], null];
        yield 'dry run default' => [['fix', '--dry-run'], null];
        yield 'fix syntax disabled' => [['fix', '--config=disenchant.json'], false];
        yield 'dry run syntax enabled' => [['fix', '--dry-run', '--config=disenchant.json'], true];
    }

    /** @param list<string> $arguments */
    #[DataProvider('unsafeInsertionModes')]
    #[CodeceptionDataProvider('unsafeInsertionModes')]
    public function testUnsafeLaterInsertionBlocksEveryWrite(array $arguments, ?bool $syntax): void
    {
        if ($syntax !== null) {
            file_put_contents(
                $this->root . '/disenchant.json',
                $syntax ? '{"version":1,"verification":{"syntax":true}}' :
                    '{"version":1,"verification":{"syntax":false}}',
            );
        }
        file_put_contents($this->root . '/a.php', self::SOURCE);
        file_put_contents($this->root . '/b.php', self::UNSAFE_INSERTION_SOURCE);
        [$exit, $output, $error] = ConsoleProcess::run($this->root, ...[...$arguments, 'a.php', 'b.php']);

        self::assertSame(3, $exit, $error);
        self::assertStringContainsString('failed', $output);
        self::assertSame("The changes could not be planned.\n", $error);
        self::assertSame(self::SOURCE, file_get_contents($this->root . '/a.php'));
        self::assertSame(self::UNSAFE_INSERTION_SOURCE, file_get_contents($this->root . '/b.php'));
    }

    /** @return iterable<string, array{string}> */
    public static function sourceCommands(): iterable
    {
        yield 'check' => ['check'];
        yield 'fix' => ['fix'];
    }

    #[DataProvider('sourceCommands')]
    #[CodeceptionDataProvider('sourceCommands')]
    public function testMalformedSourceReportsParseFailure(string $command): void
    {
        $source = '<?php class Broken { function x( {';
        file_put_contents($this->root . '/sample.php', $source);
        [$exit, $output, $error] = ConsoleProcess::run($this->root, $command, 'sample.php');

        self::assertSame(3, $exit);
        self::assertStringContainsString($command . ': failed', $output);
        self::assertSame("A source file could not be parsed.\n", $error);
        self::assertSame($source, file_get_contents($this->root . '/sample.php'));
    }

    private function writeSource(): void
    {
        file_put_contents($this->root . '/sample.php', self::SOURCE);
    }

    /** @return list<string> */
    private function extraFiles(): array
    {
        $entries = array_map(
            basename(...),
            $this->globOrEmpty($this->root),
        );
        sort($entries);

        return array_values(array_diff($entries, ['sample.php']));
    }

    private function removeTree(string $path): void
    {
        foreach ($this->globOrEmpty($path) as $entry) {
            is_dir($entry) ? $this->removeTree($entry) : @unlink($entry);
        }
        @rmdir($path);
    }

    /** @return list<string> */
    private function globOrEmpty(string $dir): array
    {
        $entries = @scandir($dir);

        if ($entries === false) {
            return [];
        }

        $paths = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $paths[] = $dir . '/' . $entry;
        }
        sort($paths);

        return $paths;
    }
}
