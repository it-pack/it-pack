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
     * A single-line class body: the line-based rewriter appends the promoted
     * constant after the closing brace, so the proposed content does not lint.
     */
    private const string LINT_FAILING_SOURCE =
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
        yield 'check existing' => [['check'], true];
        yield 'dry run existing' => [['fix', '--dry-run'], true];
        yield 'fix existing' => [['fix'], true];
        yield 'fix missing' => [['fix'], false];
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

        self::assertSame(2, $exit);
        self::assertSame("The configuration is invalid.\n", $error);
        self::assertStringNotContainsString('secret registry content', $output . $error);
        self::assertSame(self::SOURCE, file_get_contents($this->root . '/sample.php'));
        if ($existing) {
            self::assertSame($original, file_get_contents($registry));
        } else {
            self::assertFileDoesNotExist($registry);
        }
        self::assertSame([], glob($this->root . '/.disenchant-*'));
    }

    public function testSyntaxVerificationFailureBlocksFix(): void
    {
        file_put_contents($this->root . '/disenchant.json', '{"version":1,"verification":{"syntax":true}}');
        file_put_contents($this->root . '/sample.php', self::LINT_FAILING_SOURCE);
        [$exit, $output, $error] = ConsoleProcess::run(
            $this->root,
            'fix',
            '--config=disenchant.json',
            'sample.php',
        );
        self::assertSame(3, $exit, $error);
        self::assertStringContainsString('fix: failed', $output);
        self::assertSame(self::LINT_FAILING_SOURCE, file_get_contents($this->root . '/sample.php'));
        self::assertStringContainsString('could not be verified', $error);
    }

    public function testFixDefaultModeRejectsUnlintableOutput(): void
    {
        file_put_contents($this->root . '/sample.php', self::LINT_FAILING_SOURCE);
        [$exit, $output, $error] = ConsoleProcess::run(
            $this->root,
            'fix',
            'sample.php',
        );
        self::assertSame(3, $exit, $error);
        self::assertStringContainsString('fix: failed', $output);
        self::assertSame(self::LINT_FAILING_SOURCE, file_get_contents($this->root . '/sample.php'));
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
    public static function invalidProposalModes(): iterable
    {
        yield 'check default' => [['check'], null];
        yield 'fix default' => [['fix'], null];
        yield 'dry run default' => [['fix', '--dry-run'], null];
        yield 'fix syntax disabled' => [['fix', '--config=disenchant.json'], false];
        yield 'dry run syntax enabled' => [['fix', '--dry-run', '--config=disenchant.json'], true];
    }

    /** @param list<string> $arguments */
    #[DataProvider('invalidProposalModes')]
    #[CodeceptionDataProvider('invalidProposalModes')]
    public function testInvalidLaterProposalBlocksEveryWrite(array $arguments, ?bool $syntax): void
    {
        if ($syntax !== null) {
            file_put_contents(
                $this->root . '/disenchant.json',
                $syntax ? '{"version":1,"verification":{"syntax":true}}' :
                    '{"version":1,"verification":{"syntax":false}}',
            );
        }
        file_put_contents($this->root . '/a.php', self::SOURCE);
        file_put_contents($this->root . '/b.php', self::LINT_FAILING_SOURCE);
        [$exit, $output, $error] = ConsoleProcess::run($this->root, ...[...$arguments, 'a.php', 'b.php']);

        self::assertSame(3, $exit, $error);
        self::assertStringContainsString('failed', $output);
        self::assertStringContainsString('could not be verified', $error);
        self::assertSame(self::SOURCE, file_get_contents($this->root . '/a.php'));
        self::assertSame(self::LINT_FAILING_SOURCE, file_get_contents($this->root . '/b.php'));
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
