<?php

declare(strict_types=1);

namespace Tests\Integration;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use ItPack\DisenchantIt\Factory\DisenchanterFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ArchitectureRulesTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, bool}> */
    public static function forbiddenDependencies(): iterable
    {
        $modes = is_file(dirname(__DIR__, 4) . '/tools/qa/phparkitect/base.php') ? [false, true] : [false];
        foreach ($modes as $shared) {
            $mode = $shared ? 'shared' : 'split';
            yield "$mode command to console" => [
                'Command',
                'ItPack\DisenchantItCommand\Console\Forbidden',
                'because of component architecture',
                $shared,
            ];
            yield "$mode nested command to console" => [
                'Command\\UseCase',
                'ItPack\DisenchantItCommand\Console\Forbidden',
                'because of component architecture',
                $shared,
            ];
            foreach ([
                'Request' => ['Report', 'UseCase', 'Dispatch'],
                'Report' => ['UseCase', 'Dispatch'],
                'UseCase' => ['Dispatch'],
            ] as $source => $targets) {
                foreach ($targets as $target) {
                    yield "$mode $source to $target" => [
                        'Command\\' . $source,
                        'ItPack\\DisenchantItCommand\\Command\\' . $target . '\\Forbidden',
                        'command dependencies must follow request, report, use case, dispatch direction',
                        $shared,
                    ];
                }
            }
            yield "$mode console to factory" => [
                'Console',
                'ItPack\DisenchantItCommand\Factory\Forbidden',
                'because of component architecture',
                $shared,
            ];
            yield "$mode factory to console" => [
                'Factory',
                'ItPack\DisenchantItCommand\Console\Forbidden',
                'because of component architecture',
                $shared,
            ];
            yield "$mode root to RunIt" => [
                '',
                'ItPack\RunIt\Forbidden',
                'root-level classes must not bypass integration boundaries',
                $shared,
            ];
            yield "$mode command to RunIt" => [
                'Command',
                'ItPack\RunIt\Forbidden',
                'Command handling must not depend on RunIt',
                $shared,
            ];
            yield "$mode nested command to RunIt" => [
                'Command\\UseCase',
                'ItPack\RunIt\Forbidden',
                'Command handling must not depend on RunIt',
                $shared,
            ];
            yield "$mode command to SDK factory" => [
                'Command',
                DisenchanterFactory::class,
                'application code must not depend on the concrete SDK factory',
                $shared,
            ];
            yield "$mode nested command to SDK factory" => [
                'Command\\UseCase',
                DisenchanterFactory::class,
                'application code must not depend on the concrete SDK factory',
                $shared,
            ];
            yield "$mode core to SDK factory" => [
                'Core',
                DisenchanterFactory::class,
                'application code must not depend on the concrete SDK factory',
                $shared,
            ];
        }
    }

    #[DataProvider('forbiddenDependencies')]
    #[CodeceptionDataProvider('forbiddenDependencies')]
    public function testForbiddenDependenciesAreRejected(
        string $namespace,
        string $dependency,
        string $reason,
        bool $shared,
    ): void {
        [$exitCode, $output] = $this->checkFixture($namespace, $dependency, $shared);

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('depends on ' . $dependency, $output);
        self::assertStringContainsString($reason, $output);
    }

    public function testFactoryCanDependOnRunItAtIntegrationBoundary(): void
    {
        [$exitCode, $output] = $this->checkFixture('Factory', 'ItPack\\RunIt\\SomeInterface');

        self::assertSame(0, $exitCode, $output);
    }

    public function testFactoryCanDependOnSdkFactoryAtIntegrationBoundary(): void
    {
        [$exitCode, $output] = $this->checkFixture('Factory', DisenchanterFactory::class);

        self::assertSame(0, $exitCode, $output);
    }

    public function testInvokableServiceRequiresInterface(): void
    {
        [$exitCode, $output] = $this->checkFixture(
            'Command',
            '',
            false,
            'final class Fixture { public function __invoke(): void {} }',
        );

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('implements no interface for __invoke', $output);
    }

    public function testInvokableServiceWithInterfaceIsAllowed(): void
    {
        [$exitCode, $output] = $this->checkFixture(
            'Command',
            '',
            false,
            'interface Port { public function __invoke(): void; } final class Fixture'
            . ' implements Port { public function __invoke(): void {} }',
        );

        self::assertSame(0, $exitCode, $output);
    }

    /** @return array{int|null, string} */
    private function checkFixture(
        string $namespace,
        string $dependency,
        bool $shared = false,
        ?string $declaration = null,
    ): array {
        $package = dirname(__DIR__, 2);
        $temporary = sys_get_temp_dir() . '/disenchant-architecture-' . bin2hex(random_bytes(8));
        $directory = $temporary . '/src/package';
        mkdir($temporary);
        mkdir($temporary . '/src');
        mkdir($directory);
        mkdir($directory . '/src');
        mkdir($directory . '/tools');
        if ($shared) {
            mkdir($temporary . '/tools');
            mkdir($temporary . '/tools/qa');
            mkdir($temporary . '/tools/qa/phparkitect');
            copy(
                $package . '/../../tools/qa/phparkitect/base.php',
                $temporary . '/tools/qa/phparkitect/base.php',
            );
            copy(
                $package . '/../../tools/qa/phparkitect/forbid-sibling.php',
                $temporary . '/tools/qa/phparkitect/forbid-sibling.php',
            );
        }
        copy($package . '/phparkitect.php', $directory . '/phparkitect.php');
        copy($package . '/tools/phparkitect.php', $directory . '/tools/phparkitect.php');
        $suffix = $namespace === '' ? '' : '\\' . $namespace;
        $declaration ??= "interface Fixture { public function dependency(\\{$dependency} \$dependency): void; }";
        file_put_contents(
            $directory . '/src/Fixture.php',
            "<?php\nnamespace ItPack\\DisenchantItCommand{$suffix};\n{$declaration}\n",
        );
        file_put_contents(
            $directory . '/autoload.php',
            "<?php\nrequire " . var_export($package . '/vendor/autoload.php', true)
            . ";\nrequire __DIR__ . '/src/Fixture.php';\n",
        );

        try {
            $process = new Process([
                PHP_BINARY,
                $package . '/vendor/bin/phparkitect',
                'check',
                '--skip-baseline',
                '--autoload=' . $directory . '/autoload.php',
                '--config=' . $directory . '/phparkitect.php',
                '--no-ansi',
            ], $directory, ['SHELL_VERBOSITY' => '0']);
            $process->run();

            return [$process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
        } finally {
            unlink($directory . '/src/Fixture.php');
            unlink($directory . '/autoload.php');
            unlink($directory . '/tools/phparkitect.php');
            unlink($directory . '/phparkitect.php');
            rmdir($directory . '/src');
            rmdir($directory . '/tools');
            rmdir($directory);
            rmdir($temporary . '/src');
            if ($shared) {
                unlink($temporary . '/tools/qa/phparkitect/base.php');
                unlink($temporary . '/tools/qa/phparkitect/forbid-sibling.php');
                rmdir($temporary . '/tools/qa/phparkitect');
                rmdir($temporary . '/tools/qa');
                rmdir($temporary . '/tools');
            }
            rmdir($temporary);
        }
    }
}
