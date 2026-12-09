<?php

declare(strict_types=1);

namespace Tests\Integration;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use ItPack\DisenchantIt\Factory\DisenchanterFactory as SdkDisenchanterFactory;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ConsoleProcess;

final class ConfiguredPromotionConsoleTest extends TestCase
{
    #[DataProvider('fqcnCases')]
    #[CodeceptionDataProvider('fqcnCases')]
    public function testFqcnToggleMatchesSdkAlongsideOrdinaryPromotion(bool $enabled): void
    {
        $root = sys_get_temp_dir() . '/promotion-fqcn-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php\nnamespace App;\nclass Example {\n"
            . " public function type(): string { return 'App\\\\Example'; }\n"
            . " public function token(): string { return 'ordinary_token'; }\n}\n";
        file_put_contents($root . '/source.php', $source);
        file_put_contents($root . '/disenchant.json', json_encode([
            'version' => 1,
            'paths' => ['source.php'],
            'promotion' => ['fqcn' => $enabled],
        ], JSON_THROW_ON_ERROR));

        try {
            $sdk = SdkDisenchanterFactory::createWithScope(
                new DisenchantScope(convertFqcnToClassConst: $enabled),
            )->build();
            $expected = $sdk->rewrite($source, relativePath: 'source.php');
            self::assertStringContainsString('ORDINARY_TOKEN', $expected);
            if ($enabled) {
                self::assertStringContainsString('\\App\\Example::class', $expected);
            } else {
                self::assertStringContainsString("'App\\\\Example'", $expected);
                self::assertStringNotContainsString('\\App\\Example::class', $expected);
            }

            [$check, , $error] = ConsoleProcess::run($root, 'check');
            self::assertSame(1, $check, $error);
            [$dry, , $error] = ConsoleProcess::run($root, 'fix', '--dry-run');
            self::assertSame(1, $dry, $error);
            self::assertSame($source, file_get_contents($root . '/source.php'));
            [$fix, , $error] = ConsoleProcess::run($root, 'fix');
            self::assertSame(0, $fix, $error);
            self::assertSame($expected, file_get_contents($root . '/source.php'));
            [$second, , $error] = ConsoleProcess::run($root, 'fix');
            self::assertSame(0, $second, $error);
            self::assertSame($expected, file_get_contents($root . '/source.php'));
            [$clean, , $error] = ConsoleProcess::run($root, 'check');
            self::assertSame(0, $clean, $error);
        } finally {
            unlink($root . '/disenchant.json');
            unlink($root . '/source.php');
            rmdir($root);
        }
    }

    /** @return array<string, array{bool}> */
    public static function fqcnCases(): array
    {
        return ['fqcn enabled' => [true], 'fqcn disabled' => [false]];
    }

    #[DataProvider('combinedPromotionCases')]
    #[CodeceptionDataProvider('combinedPromotionCases')]
    public function testScopedPromotionMatchesSdkAndIsIdempotent(bool $flagSets, bool $backedEnums): void
    {
        $root = sys_get_temp_dir() . '/promotion-scope-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php\nclass Widget {\n public function permissions(): int {\n"
            . "  \$label = 'private_token';\n  \$mode = 2 | 4 | 8;\n  return \$mode;\n }\n}\n";
        $excluded = "<?php\nclass Other {\n public function value(): string { return 'other_token'; }\n}\n";
        file_put_contents($root . '/source.php', $source);
        file_put_contents($root . '/excluded.php', $excluded);
        file_put_contents($root . '/disenchant.json', json_encode([
            'version' => 1,
            'paths' => ['source.php', 'excluded.php'],
            'scope' => ['excludePaths' => ['excluded.php'], 'excludeLiteralValues' => ['private_token']],
            'promotion' => ['flagSets' => $flagSets, 'backedEnums' => $backedEnums],
        ], JSON_THROW_ON_ERROR));

        try {
            $scope = new DisenchantScope(
                excludePaths: ['excluded.php'],
                excludeLiteralValues: ['private_token'],
            );
            $sdk = SdkDisenchanterFactory::createWithScope(
                $scope,
                flagSets: $flagSets,
                backedEnums: $backedEnums,
            )->build();
            $expected = $sdk->rewrite($source, relativePath: 'source.php');
            self::assertNotSame($source, $expected);
            self::assertStringContainsString("'private_token'", $expected);
            if ($flagSets) {
                self::assertStringContainsString('public const int Mode2 = 2;', $expected);
                self::assertStringContainsString('self::Mode2', $expected);
                self::assertStringNotContainsString('enum Mode:', $expected);
            } else {
                self::assertStringContainsString('enum Mode: int', $expected);
                self::assertStringContainsString('Mode::', $expected);
            }
            self::assertSame($excluded, $sdk->rewrite($excluded, relativePath: 'excluded.php'));

            [$checkExit, , $checkError] = ConsoleProcess::run($root, 'check');
            [$dryExit, , $dryError] = ConsoleProcess::run($root, 'fix', '--dry-run');
            self::assertSame(1, $checkExit, $checkError);
            self::assertSame(1, $dryExit, $dryError);
            self::assertSame($source, file_get_contents($root . '/source.php'));
            self::assertSame($excluded, file_get_contents($root . '/excluded.php'));

            [$fixExit, , $fixError] = ConsoleProcess::run($root, 'fix');
            self::assertSame(0, $fixExit, $fixError);
            self::assertSame($expected, file_get_contents($root . '/source.php'));
            self::assertSame($excluded, file_get_contents($root . '/excluded.php'));
            [$secondExit, , $secondError] = ConsoleProcess::run($root, 'fix');
            self::assertSame(0, $secondExit, $secondError);
            self::assertSame($expected, file_get_contents($root . '/source.php'));
            [$cleanExit, , $cleanError] = ConsoleProcess::run($root, 'check');
            self::assertSame(0, $cleanExit, $cleanError);
        } finally {
            unlink($root . '/disenchant.json');
            unlink($root . '/source.php');
            unlink($root . '/excluded.php');
            rmdir($root);
        }
    }

    /** @return array<string, array{bool, bool}> */
    public static function combinedPromotionCases(): array
    {
        return [
            'flags and enums enabled' => [true, true],
            'flags enabled' => [true, false],
            'enum fallback' => [false, true],
        ];
    }

    /** @param array<string, bool> $promotion */
    #[DataProvider('promotionCases')]
    #[CodeceptionDataProvider('promotionCases')]
    public function testPromotionSwitchesAffectCheckAndDryRun(
        string $source,
        array $promotion,
        int $expectedExit,
        ?string $expectedTarget = null,
    ): void {
        $root = sys_get_temp_dir() . '/promotion-config-' . bin2hex(random_bytes(8));
        mkdir($root);
        file_put_contents($root . '/source.php', $source);
        file_put_contents($root . '/disenchant.json', json_encode([
            'version' => 1, 'paths' => ['source.php'], 'promotion' => (object) $promotion,
        ], JSON_THROW_ON_ERROR));

        try {
            [$checkExit] = ConsoleProcess::run($root, 'check');
            [$dryExit] = ConsoleProcess::run($root, 'fix', '--dry-run');
            self::assertSame($expectedExit, $checkExit);
            self::assertSame($expectedExit, $dryExit);
            self::assertSame($source, file_get_contents($root . '/source.php'));
            [$fixExit] = ConsoleProcess::run($root, 'fix');
            self::assertSame($expectedExit === 1 ? 0 : $expectedExit, $fixExit);
            if ($expectedExit === 1) {
                $rewritten = file_get_contents($root . '/source.php');
                self::assertIsString($rewritten);
                self::assertNotSame($source, $rewritten);
                if ($expectedTarget !== null) {
                    self::assertStringContainsString($expectedTarget, $rewritten);
                    self::assertStringNotContainsString('enum ', $rewritten);
                    [$secondExit, , $secondError] = ConsoleProcess::run($root, 'fix');
                    self::assertSame(0, $secondExit, $secondError);
                    self::assertSame($rewritten, file_get_contents($root . '/source.php'));
                }
            } else {
                self::assertSame($source, file_get_contents($root . '/source.php'));
            }
        } finally {
            unlink($root . '/disenchant.json');
            unlink($root . '/source.php');
            rmdir($root);
        }
    }

    /** @return array<string, array{string, array<string, bool>, int, 3?: string}> */
    public static function promotionCases(): array
    {
        $flags = "<?php\nclass Widget {\n public function permissions(): int {\n"
            . "  \$mode = 2 | 4 | 8;\n  return \$mode;\n }\n}\n";
        $enums = "<?php\nclass Order {\n public function status(bool \$open): string {\n"
            . "  \$status = 'new';\n  if (!\$open) { \$status = 'closed'; }\n  return \$status;\n }\n}\n";
        $constant = "<?php\nclass Order {\n public function token(): string {\n"
            . "  return 'order_token';\n }\n}\n";

        return [
            'flags default' => [$flags, [], 1],
            'flags enabled while enums disabled' => [$flags, ['backedEnums' => false], 1],
            'flags disabled with enum fallback' => [$flags, ['flagSets' => false], 1],
            'flags and enums disabled' => [$flags, ['flagSets' => false, 'backedEnums' => false], 3],
            'enums default' => [$enums, [], 1],
            'enums enabled while flags disabled' => [$enums, ['flagSets' => false], 1],
            'enums disabled' => [$enums, ['backedEnums' => false], 3],
            'safe constant with both targets disabled' => [
                $constant, ['flagSets' => false, 'backedEnums' => false], 1, 'private const',
            ],
        ];
    }
}
