<?php

declare(strict_types=1);

namespace Tests\Integration;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

#[CoversNothing]
final class ComplexityGateTest extends TestCase
{
    /** @return array<string, array{string, int, list<string>, list<string>}> */
    public static function fixtures(): array
    {
        return [
            'under limit succeeds' => ['passing', 0, ['Complexity: 0 violation(s)'], []],
            'threshold and boolean operators' => ['threshold', 1, ['rejected has complexity 6'], ['allowed has']],
            'nested closures independent of outer' => [
                'nested', 1, ['closure has complexity 6', 'arrow function has complexity 6'], ['outer has'],
            ],
            'control flow and trait methods' => [
                'constructs', 1, ['branches has complexity 6', 'alternatives has complexity 6'], [],
            ],
            'block hooks independently scored' => [
                'block-hooks', 1, ['property $value get hook has complexity 6', '1 violation(s)'],
                ['property $value set hook', 'closure has complexity'],
            ],
            'expression hooks independently scored' => [
                'expression-hooks', 1, ['property $value set hook has complexity 6', '1 violation(s)'],
                ['property $value get hook', 'closure has complexity'],
            ],
            'invalid syntax fails closed' => ['invalid', 2, ['Complexity check failed:'], []],
        ];
    }

    /**
     * @param list<string> $expected
     * @param list<string> $absent
     */
    #[DataProvider('fixtures')]
    #[CodeceptionDataProvider('fixtures')]
    public function testFixtures(string $fixture, int $exitCode, array $expected, array $absent): void
    {
        $root = sys_get_temp_dir() . '/complexity-' . bin2hex(random_bytes(8));
        mkdir($root . '/nested', 0o777, true);
        $source = __DIR__ . '/../fixtures/complexity/' . $fixture . '.txt';
        copy($source, $root . '/nested/example.php');

        try {
            [$status, $output] = $this->runComplexityLint($root);
            foreach ($expected as $message) {
                self::assertStringContainsString($message, $output);
            }
            foreach ($absent as $message) {
                self::assertStringNotContainsString($message, $output);
            }
            self::assertSame($exitCode, $status, $output);
        } finally {
            unlink($root . '/nested/example.php');
            rmdir($root . '/nested');
            rmdir($root);
        }
    }

    public function testMissingRootFailsClosed(): void
    {
        $root = sys_get_temp_dir() . '/complexity-missing-' . bin2hex(random_bytes(8));
        [$status, $output] = $this->runComplexityLint($root);
        self::assertSame(2, $status);
        self::assertStringContainsString('Complexity check failed:', $output);
    }

    /** @return array{int, string} */
    private function runComplexityLint(string $root): array
    {
        $script = dirname(__DIR__, 2) . '/tools/lint/complexity.php';
        $output = '';
        $process = new Process([PHP_BINARY, $script, $root]);
        $process->setTimeout(60.0);
        $process->run(static function ($type, $data) use (&$output): void {
            $output .= $data;
        });

        return [$process->getExitCode() ?? 1, $output];
    }
}
