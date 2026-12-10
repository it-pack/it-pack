<?php

declare(strict_types=1);

namespace Tests\Integration;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ConsoleProcess;

final class ScopePromotionMatrixTest extends TestCase
{
    /** @param array<string, array<string, bool|int>> $configuration */
    #[DataProvider('scopeCases')]
    #[CodeceptionDataProvider('scopeCases')]
    public function testScopeSwitchesControlDetection(string $source, array $configuration, bool $detected): void
    {
        $root = sys_get_temp_dir() . '/scope-matrix-' . bin2hex(random_bytes(8));
        mkdir($root);
        file_put_contents($root . '/source.php', $source);
        file_put_contents($root . '/disenchant.json', json_encode($configuration + [
            'version' => 1, 'paths' => ['source.php'], 'output' => ['format' => 'json'],
        ], JSON_THROW_ON_ERROR));

        try {
            [$exit, $stdout, $stderr] = ConsoleProcess::run($root, 'detect');
            self::assertSame(0, $exit, $stderr);
            $result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($result);
            self::assertArrayHasKey('findings', $result);
            self::assertIsArray($result['findings']);
            self::assertSame($detected, $result['findings'] !== []);
            self::assertSame($source, file_get_contents($root . '/source.php'));
        } finally {
            unlink($root . '/disenchant.json');
            unlink($root . '/source.php');
            rmdir($root);
        }
    }

    /** @return array<string, array{string, array<string, array<string, bool|int>>, bool}> */
    public static function scopeCases(): array
    {
        $fqcn = "<?php\nclass C { public function value(): string { return 'App\\\\Example'; } }\n";
        $heredoc = "<?php\nclass C { public function value(): string { return <<<'SQL'\n"
            . "SELECT * FROM users\nSQL; } }\n";

        return [
            'fqcn disabled' => [$fqcn, ['promotion' => ['fqcn' => false]], false],
            'fqcn enabled' => [$fqcn, ['promotion' => ['fqcn' => true]], true],
            'heredoc over limit' => [$heredoc, ['scope' => ['maxHeredocBodyChars' => 5]], false],
            'heredoc within limit' => [$heredoc, ['scope' => ['maxHeredocBodyChars' => 100]], true],
            'heredoc unlimited' => [$heredoc, ['scope' => ['maxHeredocBodyChars' => 0]], true],
        ];
    }

    public function testCombinedScopeAndFlagPromotionRestrictActualWrites(): void
    {
        $root = sys_get_temp_dir() . '/scope-promotion-' . bin2hex(random_bytes(8));
        mkdir($root);
        mkdir($root . '/src');
        mkdir($root . '/tests');
        $source = "<?php\nclass Widget {\n public function permissions(): int {\n"
            . "  \$label = 'private_token';\n  \$mode = 2 | 4 | 8;\n  return \$mode;\n }\n}\n";
        file_put_contents($root . '/src/included.php', $source);
        file_put_contents($root . '/src/excluded.php', $source);
        file_put_contents($root . '/tests/ignored.php', $source);
        file_put_contents($root . '/disenchant.json', json_encode([
            'version' => 1,
            'paths' => ['src', 'tests'],
            'scope' => [
                'includePaths' => ['src/**', 'tests/**'],
                'excludePaths' => ['src/excluded.php'],
                'excludeLiteralValues' => ['private_token'],
                'ignoreTests' => true,
            ],
            'promotion' => ['flagSets' => true, 'backedEnums' => false],
        ], JSON_THROW_ON_ERROR));

        try {
            [$check, , $error] = ConsoleProcess::run($root, 'check');
            self::assertSame(1, $check, $error);
            [$dry, , $error] = ConsoleProcess::run($root, 'fix', '--dry-run');
            self::assertSame(1, $dry, $error);
            self::assertSame($source, file_get_contents($root . '/src/included.php'));
            [$fix, , $error] = ConsoleProcess::run($root, 'fix');
            self::assertSame(0, $fix, $error);
            $rewritten = file_get_contents($root . '/src/included.php');
            self::assertIsString($rewritten);
            self::assertNotSame($source, $rewritten);
            self::assertStringContainsString("'private_token'", $rewritten);
            self::assertStringContainsString('self::', $rewritten);
            self::assertSame($source, file_get_contents($root . '/src/excluded.php'));
            self::assertSame($source, file_get_contents($root . '/tests/ignored.php'));
            [$second, , $error] = ConsoleProcess::run($root, 'fix');
            self::assertSame(0, $second, $error);
            self::assertSame($rewritten, file_get_contents($root . '/src/included.php'));
        } finally {
            unlink($root . '/disenchant.json');
            unlink($root . '/src/included.php');
            unlink($root . '/src/excluded.php');
            unlink($root . '/tests/ignored.php');
            rmdir($root . '/src');
            rmdir($root . '/tests');
            rmdir($root);
        }
    }

    /** @param array<string, bool> $promotion */
    #[DataProvider('scopedPromotionCases')]
    #[CodeceptionDataProvider('scopedPromotionCases')]
    public function testScopedPromotionWritesOnlyIncludedPath(
        string $source,
        array $promotion,
        string $target,
        string $reference,
    ): void {
        $root = sys_get_temp_dir() . '/scoped-target-' . bin2hex(random_bytes(8));
        mkdir($root);
        mkdir($root . '/src');
        file_put_contents($root . '/src/included.php', $source);
        file_put_contents($root . '/src/excluded.php', $source);
        file_put_contents($root . '/disenchant.json', json_encode([
            'version' => 1,
            'paths' => ['src'],
            'scope' => ['includePaths' => ['src/**'], 'excludePaths' => ['src/excluded.php']],
            'promotion' => $promotion,
        ], JSON_THROW_ON_ERROR));

        try {
            [$check, , $error] = ConsoleProcess::run($root, 'check');
            self::assertSame(1, $check, $error);
            [$dry, , $error] = ConsoleProcess::run($root, 'fix', '--dry-run');
            self::assertSame(1, $dry, $error);
            self::assertSame($source, file_get_contents($root . '/src/included.php'));
            self::assertSame($source, file_get_contents($root . '/src/excluded.php'));
            [$fix, , $error] = ConsoleProcess::run($root, 'fix');
            self::assertSame(0, $fix, $error);
            $rewritten = file_get_contents($root . '/src/included.php');
            self::assertIsString($rewritten);
            self::assertStringContainsString($target, $rewritten);
            self::assertStringContainsString($reference, $rewritten);
            self::assertSame($source, file_get_contents($root . '/src/excluded.php'));
            [$second, , $error] = ConsoleProcess::run($root, 'fix');
            self::assertSame(0, $second, $error);
            self::assertSame($rewritten, file_get_contents($root . '/src/included.php'));
            [$clean, , $error] = ConsoleProcess::run($root, 'check');
            self::assertSame(0, $clean, $error);
        } finally {
            unlink($root . '/disenchant.json');
            unlink($root . '/src/included.php');
            unlink($root . '/src/excluded.php');
            rmdir($root . '/src');
            rmdir($root);
        }
    }

    /** @return array<string, array{string, array<string, bool>, string, string}> */
    public static function scopedPromotionCases(): array
    {
        return [
            'backed enum with excluded path' => [
                "<?php\nclass Order {\n public function status(bool \$open): string {\n"
                    . "  \$status = 'new';\n  if (!\$open) { \$status = 'closed'; }\n  return \$status;\n }\n}\n",
                ['flagSets' => false, 'backedEnums' => true],
                'enum Status: string',
                'Status::New->value',
            ],
            'fqcn enabled with excluded path' => [
                "<?php\nnamespace App;\nclass Example {\n public function value(): string {\n"
                    . "  return 'App\\\\Example';\n }\n}\n",
                ['fqcn' => true, 'flagSets' => false, 'backedEnums' => false],
                'return \\App\\Example::class;',
                '\\App\\Example::class',
            ],
        ];
    }

    /** @param array<string, bool> $promotion */
    #[DataProvider('namingPromotionCases')]
    #[CodeceptionDataProvider('namingPromotionCases')]
    public function testScopedNamingAndPromotionTogether(
        string $body,
        array $promotion,
        string $target,
    ): void {
        $root = sys_get_temp_dir() . '/scope-naming-promotion-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php\nnamespace App;\nclass Example {\n"
            . " public function token(): string { return 'private_token'; }\n"
            . " public function ignored(): string { return 'ignored_token'; }\n"
            . $body . "\n}\n";
        $excluded = "<?php\nclass Other { public function token(): string { return 'private_token'; } }\n";
        file_put_contents($root . '/source.php', $source);
        file_put_contents($root . '/excluded.php', $excluded);
        file_put_contents($root . '/disenchant.json', json_encode([
            'version' => 1,
            'paths' => ['source.php', 'excluded.php'],
            'scope' => ['excludePaths' => ['excluded.php'], 'excludeLiteralValues' => ['ignored_token']],
            'promotion' => $promotion,
            'naming' => ['prefix' => 'APP_'],
            'dictionary' => ['private_token' => 'CUSTOM_TOKEN', 'ignored_token' => 'MUST_NOT_APPEAR'],
        ], JSON_THROW_ON_ERROR));

        try {
            [$check, , $error] = ConsoleProcess::run($root, 'check');
            self::assertSame(1, $check, $error);
            [$dry, , $error] = ConsoleProcess::run($root, 'fix', '--dry-run');
            self::assertSame(1, $dry, $error);
            self::assertSame($source, file_get_contents($root . '/source.php'));
            self::assertSame($excluded, file_get_contents($root . '/excluded.php'));
            [$fix, , $error] = ConsoleProcess::run($root, 'fix');
            self::assertSame(0, $fix, $error);
            $rewritten = file_get_contents($root . '/source.php');
            self::assertIsString($rewritten);
            self::assertStringContainsString('APP_CUSTOM_TOKEN', $rewritten);
            self::assertStringContainsString('self::APP_CUSTOM_TOKEN', $rewritten);
            self::assertStringContainsString("'ignored_token'", $rewritten);
            self::assertStringNotContainsString('MUST_NOT_APPEAR', $rewritten);
            self::assertStringContainsString($target, $rewritten);
            self::assertSame($excluded, file_get_contents($root . '/excluded.php'));
            [$second, , $error] = ConsoleProcess::run($root, 'fix');
            self::assertSame(0, $second, $error);
            self::assertSame($rewritten, file_get_contents($root . '/source.php'));
            [$clean, , $error] = ConsoleProcess::run($root, 'check');
            self::assertSame(0, $clean, $error);
        } finally {
            unlink($root . '/disenchant.json');
            unlink($root . '/source.php');
            unlink($root . '/excluded.php');
            rmdir($root);
        }
    }

    /** @return array<string, array{string, array<string, bool>, string}> */
    public static function namingPromotionCases(): array
    {
        return [
            'flag set' => [
                " public function permissions(): int {\n  \$mode = 2 | 4 | 8;\n  return \$mode;\n }",
                ['flagSets' => true, 'backedEnums' => false],
                'self::Mode2',
            ],
            'backed enum' => [
                " public function status(bool \$open): string {\n  \$status = 'new';\n"
                    . "  if (!\$open) { \$status = 'closed'; }\n  return \$status;\n }",
                ['flagSets' => false, 'backedEnums' => true],
                'Status::New->value',
            ],
            'fqcn conversion' => [
                " public function type(): string { return 'App\\\\Example'; }",
                ['fqcn' => true, 'flagSets' => false, 'backedEnums' => false],
                '\\App\\Example::class',
            ],
        ];
    }
}
