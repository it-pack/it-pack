<?php

declare(strict_types=1);

namespace Tests\Integration;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ConsoleProcess;

#[CoversNothing]
final class SemConvParityConsoleTest extends TestCase
{
    private string $root;

    /** @return iterable<string, array{list<string>}> */
    public static function registryOperations(): iterable
    {
        yield 'check' => [['check']];
        yield 'dry run' => [['fix', '--dry-run']];
        yield 'fix' => [['fix']];
    }

    /** @param list<string> $arguments */
    #[DataProvider('registryOperations')]
    #[CodeceptionDataProvider('registryOperations')]
    public function testMalformedRegistryPreventsEveryWrite(array $arguments): void
    {
        $source = "<?php\nclass Example {\n public function value(): string { return 'magic_value'; }\n}\n";
        $registry = "<?php\nnamespace Generated;\ninterface SemConv { invalid syntax }\n";
        file_put_contents($this->root . '/sample.php', $source);
        file_put_contents($this->root . '/generated/registry.php', $registry);
        file_put_contents(
            $this->root . '/disenchant.json',
            '{"version":1,"semconv":{"enabled":true,"path":"generated/registry.php"}}',
        );

        [$exit] = $this->runCommand(...$arguments);

        self::assertSame(3, $exit);
        self::assertSame($source, file_get_contents($this->root . '/sample.php'));
        self::assertSame($registry, file_get_contents($this->root . '/generated/registry.php'));
        self::assertSame([], glob($this->root . '/.disenchant-*'));
        self::assertSame([], glob($this->root . '/generated/.disenchant-*'));
    }

    /** @param list<string> $arguments */
    #[DataProvider('registryOperations')]
    #[CodeceptionDataProvider('registryOperations')]
    public function testExistingRegistryValueCollisionPreventsEveryWrite(array $arguments): void
    {
        $source = "<?php\nclass Example {\n public function value(): string { return 'magic_value'; }\n}\n";
        $registry = "<?php\nnamespace Generated;\ninterface SemConv { public const string MAGIC_VALUE = 'other'; }\n";
        file_put_contents($this->root . '/sample.php', $source);
        file_put_contents($this->root . '/generated/registry.php', $registry);
        file_put_contents(
            $this->root . '/disenchant.json',
            '{"version":1,"semconv":{"enabled":true,"path":"generated/registry.php"}}',
        );

        [$exit] = $this->runCommand(...$arguments);

        self::assertSame(3, $exit);
        self::assertSame($source, file_get_contents($this->root . '/sample.php'));
        self::assertSame($registry, file_get_contents($this->root . '/generated/registry.php'));
        self::assertSame([], glob($this->root . '/.disenchant-*'));
        self::assertSame([], glob($this->root . '/generated/.disenchant-*'));
    }

    public function testNewRegistryPreviewsDoNotCreateFiles(): void
    {
        $source = "<?php\nclass Example {\n public function value(): string { return 'magic_value'; }\n}\n";
        file_put_contents($this->root . '/sample.php', $source);
        file_put_contents(
            $this->root . '/disenchant.json',
            '{"version":1,"semconv":{"enabled":true,"path":"generated/registry.php"}}',
        );

        [$checkExit, $check, $checkError] = $this->runCommand('check');
        self::assertSame(1, $checkExit, $checkError);
        self::assertStringContainsString('changes: 2', $check);
        self::assertSame($source, file_get_contents($this->root . '/sample.php'));
        self::assertFileDoesNotExist($this->root . '/generated/registry.php');

        [$dryExit, $dry, $dryError] = $this->runCommand('fix', '--dry-run');
        self::assertSame(1, $dryExit, $dryError);
        self::assertStringContainsString('changes: 2', $dry);
        self::assertStringContainsString('applied: 0', $dry);
        self::assertSame($source, file_get_contents($this->root . '/sample.php'));
        self::assertFileDoesNotExist($this->root . '/generated/registry.php');
        self::assertSame([], glob($this->root . '/.disenchant-*'));
        self::assertSame([], glob($this->root . '/generated/.disenchant-*'));
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/disenchant-semconv-' . bin2hex(random_bytes(8));
        mkdir($this->root);
        mkdir($this->root . '/generated');
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    public function testPreviewAndFixPreserveExistingRegistryAndAreIdempotent(): void
    {
        $source = <<<'PHP'
            <?php
            class Example
            {
                public function value(): string
                {
                    return "magic\x5fvalue";
                }

                public function ratio(): float
                {
                    $ratio = 1.2345678901234567;
                    return $ratio;
                }
            }
            PHP;
        $registry = "<?php\nnamespace Generated;\ninterface SemConv { public const string KEEP = 'preserved'; }\n";
        file_put_contents($this->root . '/sample.php', $source);
        file_put_contents($this->root . '/generated/registry.php', $registry);
        file_put_contents(
            $this->root . '/disenchant.json',
            '{"version":1,"semconv":{"enabled":true,"path":"generated/registry.php"}}',
        );

        [$checkExit, $check, $checkError] = $this->runCommand('check');
        self::assertSame(1, $checkExit, $checkError);
        self::assertStringContainsString('changes: 2', $check);
        self::assertSame($source, file_get_contents($this->root . '/sample.php'));
        self::assertSame($registry, file_get_contents($this->root . '/generated/registry.php'));

        [$dryExit, $dry, $dryError] = $this->runCommand('fix', '--dry-run');
        self::assertSame(1, $dryExit, $dryError);
        self::assertStringContainsString('changes: 2', $dry);
        self::assertStringContainsString('applied: 0', $dry);
        self::assertSame($source, file_get_contents($this->root . '/sample.php'));
        self::assertSame($registry, file_get_contents($this->root . '/generated/registry.php'));

        [$fixExit, $fix, $fixError] = $this->runCommand('fix');
        self::assertSame(0, $fixExit, $fixError);
        self::assertStringContainsString('changes: 2', $fix);
        self::assertStringContainsString('applied: 2', $fix);
        $fixedSource = file_get_contents($this->root . '/sample.php');
        $fixedRegistry = file_get_contents($this->root . '/generated/registry.php');
        self::assertIsString($fixedSource);
        self::assertIsString($fixedRegistry);
        self::assertStringNotContainsString('"magic\\x5fvalue"', $fixedSource);
        self::assertStringContainsString('\\Generated\\SemConv::MAGIC_VALUE', $fixedSource);
        self::assertStringContainsString('\\Generated\\SemConv::RATIO', $fixedSource);
        self::assertStringContainsString('return self::MAGIC_VALUE;', $fixedSource);
        self::assertStringContainsString('$ratio = self::RATIO;', $fixedSource);
        self::assertStringContainsString("KEEP = 'preserved'", $fixedRegistry);
        self::assertStringContainsString("MAGIC_VALUE = 'magic_value'", $fixedRegistry);
        self::assertStringContainsString('1.2345678901234567', $fixedRegistry);

        [$secondExit, $second, $secondError] = $this->runCommand('fix');
        self::assertSame(0, $secondExit, $secondError);
        self::assertStringContainsString('changes: 0', $second);
        [$cleanExit, $clean, $cleanError] = $this->runCommand('check');
        self::assertSame(0, $cleanExit, $cleanError);
        self::assertStringContainsString('changes: 0', $clean);
        self::assertSame($fixedSource, file_get_contents($this->root . '/sample.php'));
        self::assertSame($fixedRegistry, file_get_contents($this->root . '/generated/registry.php'));
        self::assertFileDoesNotExist($this->root . '/registry.php');
    }

    public function testIdenticalExistingEntryIsReusedWhenScanningDirectory(): void
    {
        $source = "<?php\nclass Example {\n    public function value(): string {\n"
            . "        return 'magic_value';\n    }\n}\n";
        $registry = "<?php\nnamespace Generated;\ninterface SemConv {\n"
            . "    public const string MAGIC_VALUE = 'magic_value';\n"
            . "    public const string KEEP = 'preserved';\n}\n";
        file_put_contents($this->root . '/sample.php', $source);
        file_put_contents($this->root . '/generated/registry.php', $registry);
        file_put_contents(
            $this->root . '/disenchant.json',
            '{"version":1,"semconv":{"enabled":true,"path":"generated/registry.php"}}',
        );

        [$exit, $output, $error] = ConsoleProcess::run($this->root, 'fix', '--config=disenchant.json', '.');
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('fix: success', $output);
        $fixedRegistry = file_get_contents($this->root . '/generated/registry.php');
        self::assertIsString($fixedRegistry);
        self::assertSame(1, substr_count($fixedRegistry, 'const string MAGIC_VALUE'));
        self::assertStringContainsString("KEEP = 'preserved'", $fixedRegistry);
        self::assertStringContainsString(
            '\\Generated\\SemConv::MAGIC_VALUE',
            (string) file_get_contents($this->root . '/sample.php'),
        );
        [$exit, $output, $error] = ConsoleProcess::run($this->root, 'check', '--config=disenchant.json', '.');
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('changes: 0', $output);
        self::assertSame($fixedRegistry, file_get_contents($this->root . '/generated/registry.php'));
    }

    /** @param array<string, bool> $promotion */
    #[DataProvider('promotionArtifacts')]
    #[CodeceptionDataProvider('promotionArtifacts')]
    public function testPromotionArtifactsAreNotCollectedIntoRegistry(
        string $source,
        array $promotion,
        string $artifact,
        string $excluded,
    ): void {
        $ordinary = "<?php\nclass Ordinary {\n public function value(): string { return 'ordinary_token'; }\n}\n";
        $registry = "<?php\nnamespace Generated;\ninterface SemConv { public const string KEEP = 'preserved'; }\n";
        file_put_contents($this->root . '/sample.php', $source);
        file_put_contents($this->root . '/ordinary.php', $ordinary);
        file_put_contents($this->root . '/generated/registry.php', $registry);
        file_put_contents($this->root . '/disenchant.json', json_encode([
            'version' => 1,
            'paths' => ['sample.php', 'ordinary.php'],
            'promotion' => $promotion,
            'semconv' => ['enabled' => true, 'path' => 'generated/registry.php'],
        ], JSON_THROW_ON_ERROR));

        [$exit, , $error] = ConsoleProcess::run($this->root, 'fix');

        self::assertSame(0, $exit, $error);
        $rewritten = (string) file_get_contents($this->root . '/sample.php');
        $updatedRegistry = (string) file_get_contents($this->root . '/generated/registry.php');
        self::assertStringContainsString($artifact, $rewritten);
        self::assertStringNotContainsString('\\Generated\\SemConv::', $rewritten);
        self::assertStringContainsString('\\Generated\\SemConv::ORDINARY_TOKEN', (string) file_get_contents(
            $this->root . '/ordinary.php',
        ));
        self::assertStringContainsString("KEEP = 'preserved'", $updatedRegistry);
        self::assertStringContainsString("ORDINARY_TOKEN = 'ordinary_token'", $updatedRegistry);
        self::assertSame(2, substr_count($updatedRegistry, ' const '));
        self::assertStringNotContainsString($excluded, $updatedRegistry);
    }

    /** @return iterable<string, array{string, array<string, bool>, string, string}> */
    public static function promotionArtifacts(): iterable
    {
        yield 'backed enum' => [
            "<?php\nclass Order {\n public function status(bool \$open): string {\n"
                . "  \$status = 'new';\n  if (!\$open) { \$status = 'closed'; }\n  return \$status;\n }\n}\n",
            ['flagSets' => false, 'backedEnums' => true],
            'enum Status: string',
            "'closed'",
        ];
        yield 'flag set' => [
            "<?php\nclass Widget {\n public function permissions(): int {\n"
                . "  \$mode = 2 | 4 | 8;\n  return \$mode;\n }\n}\n",
            ['flagSets' => true, 'backedEnums' => false],
            'public const int Mode2',
            'Mode2',
        ];
    }

    /** @param list<string> $arguments */
    #[DataProvider('registryOperations')]
    #[CodeceptionDataProvider('registryOperations')]
    public function testSourceRegistryDestinationConflictDoesNotWrite(array $arguments): void
    {
        $source = "<?php\nnamespace Generated;\ninterface SemConv {}\n";
        file_put_contents($this->root . '/sample.php', $source);
        file_put_contents(
            $this->root . '/disenchant.json',
            '{"version":1,"semconv":{"enabled":true,"path":"sample.php"}}',
        );
        [$exit] = $this->runCommand(...$arguments);
        self::assertSame(3, $exit);
        self::assertSame($source, file_get_contents($this->root . '/sample.php'));
        self::assertSame([], glob($this->root . '/.disenchant-*'));
    }

    public function testExistingAliasAndNewEntryWithConfigurationRelativeRegistry(): void
    {
        mkdir($this->root . '/config');
        mkdir($this->root . '/config/registries');
        $source = "<?php\nclass Example {\n"
            . " private const string EXISTING = \\Generated\\SemConv::EXISTING;\n"
            . " public function existing(): string { return self::EXISTING; }\n"
            . " public function value(): string { return 'new_value'; }\n}\n";
        $registry = "<?php\nnamespace Generated;\ninterface SemConv {\n"
            . " public const string EXISTING = 'existing';\n public const string KEEP = 'preserved';\n}\n";
        file_put_contents($this->root . '/sample.php', $source);
        file_put_contents($this->root . '/config/registries/custom.php', $registry);
        file_put_contents(
            $this->root . '/config/disenchant.json',
            '{"version":1,"semconv":{"enabled":true,"path":"registries/custom.php"}}',
        );

        [$checkExit, , $error] = ConsoleProcess::run(
            $this->root,
            'check',
            '--config=config/disenchant.json',
            'sample.php',
        );
        self::assertSame(1, $checkExit, $error);
        self::assertSame($source, file_get_contents($this->root . '/sample.php'));
        self::assertSame($registry, file_get_contents($this->root . '/config/registries/custom.php'));

        [$exit, , $error] = ConsoleProcess::run($this->root, 'fix', '--config=config/disenchant.json', 'sample.php');
        self::assertSame(0, $exit, $error);
        $fixedSource = (string) file_get_contents($this->root . '/sample.php');
        $fixedRegistry = (string) file_get_contents($this->root . '/config/registries/custom.php');
        self::assertSame(1, substr_count($fixedSource, '\\Generated\\SemConv::EXISTING'));
        self::assertStringContainsString('return self::EXISTING;', $fixedSource);
        self::assertStringContainsString('\\Generated\\SemConv::NEW_VALUE', $fixedSource);
        self::assertStringContainsString("EXISTING = 'existing'", $fixedRegistry);
        self::assertStringContainsString("KEEP = 'preserved'", $fixedRegistry);
        self::assertStringContainsString("NEW_VALUE = 'new_value'", $fixedRegistry);
        self::assertFileDoesNotExist($this->root . '/registries/custom.php');

        [$exit, $output, $error] = ConsoleProcess::run(
            $this->root,
            'fix',
            '--config=config/disenchant.json',
            'sample.php',
        );
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('changes: 0', $output);
        self::assertSame($fixedSource, file_get_contents($this->root . '/sample.php'));
        self::assertSame($fixedRegistry, file_get_contents($this->root . '/config/registries/custom.php'));
    }

    public function testLaterCrossFileCollisionPreventsAllWrites(): void
    {
        $first = "<?php\nclass First {\n public function value(): string { return 'magic_value'; }\n}\n";
        $second = "<?php\nclass Second {\n public function value(): string { return 'magic-value'; }\n}\n";
        file_put_contents($this->root . '/a.php', $first);
        file_put_contents($this->root . '/b.php', $second);
        file_put_contents(
            $this->root . '/disenchant.json',
            '{"version":1,"semconv":{"enabled":true,"path":"generated/registry.php"}}',
        );

        [$exit] = ConsoleProcess::run($this->root, 'fix', '--config=disenchant.json', 'b.php', 'a.php');
        self::assertSame(3, $exit);
        self::assertSame($first, file_get_contents($this->root . '/a.php'));
        self::assertSame($second, file_get_contents($this->root . '/b.php'));
        self::assertFileDoesNotExist($this->root . '/generated/registry.php');
    }

    public function testCrossFileRegistryIsIndependentOfSelectionOrder(): void
    {
        $first = "<?php\nclass First {\n public function value(): string { return 'first_value'; }\n}\n";
        $second = "<?php\nclass Second {\n public function value(): string { return 'second_value'; }\n}\n";
        file_put_contents($this->root . '/a.php', $first);
        file_put_contents($this->root . '/b.php', $second);
        file_put_contents(
            $this->root . '/disenchant.json',
            '{"version":1,"semconv":{"enabled":true,"path":"generated/registry.php"}}',
        );

        [$exit, , $error] = ConsoleProcess::run($this->root, 'fix', '--config=disenchant.json', 'b.php', 'a.php');
        self::assertSame(0, $exit, $error);
        $registry = file_get_contents($this->root . '/generated/registry.php');
        $fixedFirst = file_get_contents($this->root . '/a.php');
        $fixedSecond = file_get_contents($this->root . '/b.php');
        self::assertIsString($registry);
        self::assertStringContainsString('FIRST_VALUE', $registry);
        self::assertStringContainsString('SECOND_VALUE', $registry);

        unlink($this->root . '/generated/registry.php');
        file_put_contents($this->root . '/a.php', $first);
        file_put_contents($this->root . '/b.php', $second);
        [$exit, , $error] = ConsoleProcess::run($this->root, 'fix', '--config=disenchant.json', 'a.php', 'b.php');
        self::assertSame(0, $exit, $error);
        self::assertSame($registry, file_get_contents($this->root . '/generated/registry.php'));
        self::assertSame($fixedFirst, file_get_contents($this->root . '/a.php'));
        self::assertSame($fixedSecond, file_get_contents($this->root . '/b.php'));
    }

    public function testScopeExclusionDoesNotEnterRegistry(): void
    {
        $source = "<?php\nclass Example {\n public function first(): string { return 'included_value'; }\n"
            . " public function second(): string { return 'excluded_value'; }\n}\n";
        file_put_contents($this->root . '/sample.php', $source);
        file_put_contents(
            $this->root . '/disenchant.json',
            '{"version":1,"scope":{"excludeLiteralValues":["excluded_value"]},'
                . '"semconv":{"enabled":true,"path":"generated/registry.php"}}',
        );

        [$exit, , $error] = $this->runCommand('fix');
        self::assertSame(0, $exit, $error);
        $registry = (string) file_get_contents($this->root . '/generated/registry.php');
        self::assertStringContainsString('INCLUDED_VALUE', $registry);
        self::assertStringNotContainsString('excluded_value', $registry);
        self::assertStringContainsString("'excluded_value'", (string) file_get_contents($this->root . '/sample.php'));
    }

    public function testInvalidSourceProposalPreventsRegistryCreation(): void
    {
        $source = '<?php class Example { public function value(): string { return "magic_value"; } }';
        file_put_contents($this->root . '/sample.php', $source);
        file_put_contents(
            $this->root . '/disenchant.json',
            '{"version":1,"semconv":{"enabled":true,"path":"generated/registry.php"}}',
        );

        [$exit] = $this->runCommand('fix');
        self::assertSame(3, $exit);
        self::assertSame($source, file_get_contents($this->root . '/sample.php'));
        self::assertFileDoesNotExist($this->root . '/generated/registry.php');
    }

    /** @return array{int, string, string} */
    private function runCommand(string ...$arguments): array
    {
        return ConsoleProcess::run(
            $this->root,
            ...[...$arguments, '--config=disenchant.json', 'sample.php'],
        );
    }

    private function removeTree(string $path): void
    {
        $entries = scandir($path);
        foreach (array_diff($entries === false ? [] : $entries, ['.', '..']) as $entry) {
            $child = $path . '/' . $entry;
            is_dir($child) ? $this->removeTree($child) : unlink($child);
        }
        rmdir($path);
    }
}
