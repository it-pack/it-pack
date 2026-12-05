<?php

declare(strict_types=1);

namespace Tests\Integration;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ConsoleProcess;

final class ConfiguredPromotionConsoleTest extends TestCase
{
    /** @param array<string, bool> $promotion */
    #[DataProvider('promotionCases')]
    #[CodeceptionDataProvider('promotionCases')]
    public function testPromotionSwitchesAffectCheckAndDryRun(
        string $source,
        array $promotion,
        int $expectedExit,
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
                self::assertNotSame($source, file_get_contents($root . '/source.php'));
            } else {
                self::assertSame($source, file_get_contents($root . '/source.php'));
            }
        } finally {
            unlink($root . '/disenchant.json');
            unlink($root . '/source.php');
            rmdir($root);
        }
    }

    /** @return array<string, array{string, array<string, bool>, int}> */
    public static function promotionCases(): array
    {
        $flags = "<?php\nclass Widget {\n public function permissions(): int {\n"
            . "  \$mode = 2 | 4 | 8;\n  return \$mode;\n }\n}\n";
        $enums = "<?php\nclass Order {\n public function status(bool \$open): string {\n"
            . "  \$status = 'new';\n  if (!\$open) { \$status = 'closed'; }\n  return \$status;\n }\n}\n";

        return [
            'flags default' => [$flags, [], 1],
            'flags enabled while enums disabled' => [$flags, ['backedEnums' => false], 1],
            'flags disabled with enum fallback' => [$flags, ['flagSets' => false], 1],
            'flags and enums disabled' => [$flags, ['flagSets' => false, 'backedEnums' => false], 3],
            'enums default' => [$enums, [], 1],
            'enums enabled while flags disabled' => [$enums, ['flagSets' => false], 1],
            'enums disabled' => [$enums, ['backedEnums' => false], 3],
        ];
    }
}
