<?php

declare(strict_types=1);

namespace Tests\Integration;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use ItPack\ConfigureIt\Core\ConfigurationDocumentFactory;
use ItPack\ConfigureIt\Core\ConfigurationPipeline;
use ItPack\DisenchantItCommand\Adapter\ConfigurationJsonDecoder;
use ItPack\DisenchantItCommand\Adapter\ConfigurationResolver;
use ItPack\DisenchantItCommand\Adapter\PhpSyntaxVerifier;
use ItPack\DisenchantItCommand\Adapter\SourceReader;
use ItPack\DisenchantItCommand\Command\Report\ResultFactory;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\Request;
use ItPack\DisenchantItCommand\Command\UseCase\CheckUseCase;
use ItPack\DisenchantItCommand\Command\UseCase\FixUseCase;
use ItPack\DisenchantItCommand\Contract\SourceLimits;
use ItPack\DisenchantItCommand\Contract\SyntaxVerifierInterface;
use ItPack\DisenchantItCommand\Factory\DisenchanterFactory;
use ItPack\DisenchantItCommand\Factory\ProductionSourceDiscovery;
use ItPack\DisenchantItCommand\Factory\ScopeConfigurationFactory;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ConsoleProcess;

#[CoversNothing]
final class SemConvProjectParityTest extends TestCase
{
    public function testNamingFixRevalidatesUnselectedInventoryBeforeWriting(): void
    {
        $root = sys_get_temp_dir() . '/naming-root-revalidation-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php\nclass Example {\n public function value(): string { return 'private_token'; }\n}\n";
        file_put_contents($root . '/source.php', $source);
        file_put_contents($root . '/other.php', "<?php\nclass Other {}\n");
        file_put_contents($root . '/disenchant.json', '{"version":1,"paths":["source.php"],'
            . '"verification":{"syntax":true},"naming":{"prefix":"APP_"}}');
        try {
            $verifier = new readonly class ($root . '/other.php') implements SyntaxVerifierInterface {
                public function __construct(private string $path)
                {
                }

                public function isSyntaxValid(string $content): bool
                {
                    file_put_contents($this->path, "<?php\nclass Other { const NEW_VALUE = 2; }\n");
                    return true;
                }
            };
            $resolver = new ConfigurationResolver(
                new ConfigurationJsonDecoder(new Validator()),
                new ConfigurationDocumentFactory(),
                new ConfigurationPipeline(),
            );
            $fix = new FixUseCase(
                $resolver,
                ProductionSourceDiscovery::factory(),
                new SourceReader($root),
                new DisenchanterFactory(),
                $root,
                $root,
                new ResultFactory('text'),
                new ScopeConfigurationFactory(),
                [],
                new SourceLimits(),
                $verifier,
            );
            $result = $fix(new Request(CommandName::Fix, config: 'disenchant.json'));
            self::assertSame(Status::Failed, $result->status);
            self::assertSame($source, file_get_contents($root . '/source.php'));
        } finally {
            unlink($root . '/source.php');
            unlink($root . '/other.php');
            unlink($root . '/disenchant.json');
            rmdir($root);
        }
    }

    public function testNewRegistryRespectsProjectExclusionsAcrossPreviewAndFix(): void
    {
        $root = sys_get_temp_dir() . '/semconv-scoped-project-' . bin2hex(random_bytes(8));
        mkdir($root);
        mkdir($root . '/app');
        mkdir($root . '/generated');
        $original = [
            'app/First.php' => "<?php\nclass First {\n public function value(): string { return 'shared_token'; }\n"
                . " public function ignored(): string { return 'ignored_token'; }\n}\n",
            'app/Second.php' => "<?php\nclass Second {\n"
                . " public function value(): string { return 'shared_token'; }\n}\n",
            'app/Excluded.php' => "<?php\nclass Excluded {\n"
                . " public function value(): string { return 'excluded_token'; }\n}\n",
            'disenchant.json' => json_encode([
                'version' => 1,
                'paths' => ['app'],
                'scope' => ['excludePaths' => ['app/Excluded.php'], 'excludeLiteralValues' => ['ignored_token']],
                'semconv' => ['enabled' => true, 'path' => 'generated/registry.php'],
            ], JSON_THROW_ON_ERROR),
        ];
        foreach ($original as $path => $content) {
            file_put_contents($root . '/' . $path, $content);
        }

        try {
            [$check, $checkOutput, $error] = ConsoleProcess::run($root, 'check');
            self::assertSame(1, $check, $error);
            self::assertStringContainsString('changes: 3', $checkOutput);
            [$dry, $dryOutput, $error] = ConsoleProcess::run($root, 'fix', '--dry-run');
            self::assertSame(1, $dry, $error);
            self::assertStringContainsString('changes: 3', $dryOutput);
            self::assertStringContainsString('applied: 0', $dryOutput);
            foreach ($original as $path => $content) {
                self::assertSame($content, file_get_contents($root . '/' . $path), $path);
            }
            self::assertFileDoesNotExist($root . '/generated/registry.php');

            [$fix, $output, $error] = ConsoleProcess::run($root, 'fix');
            self::assertSame(0, $fix, $error);
            self::assertStringContainsString('applied: 3', $output);
            $first = (string) file_get_contents($root . '/app/First.php');
            $second = (string) file_get_contents($root . '/app/Second.php');
            $registry = (string) file_get_contents($root . '/generated/registry.php');
            self::assertStringContainsString('\\Generated\\SemConv::SHARED_TOKEN', $first);
            self::assertStringContainsString('\\Generated\\SemConv::SHARED_TOKEN', $second);
            self::assertStringContainsString("'ignored_token'", $first);
            self::assertSame(1, substr_count($registry, 'const string SHARED_TOKEN'));
            self::assertStringNotContainsString('ignored_token', $registry);
            self::assertStringNotContainsString('excluded_token', $registry);
            self::assertSame($original['app/Excluded.php'], file_get_contents($root . '/app/Excluded.php'));
            self::assertSame($original['disenchant.json'], file_get_contents($root . '/disenchant.json'));

            [$secondFix, $output, $error] = ConsoleProcess::run($root, 'fix');
            self::assertSame(0, $secondFix, $error);
            self::assertStringContainsString('changes: 0', $output);
            [$clean, $output, $error] = ConsoleProcess::run($root, 'check');
            self::assertSame(0, $clean, $error);
            self::assertStringContainsString('changes: 0', $output);
            self::assertSame($first, file_get_contents($root . '/app/First.php'));
            self::assertSame($second, file_get_contents($root . '/app/Second.php'));
            self::assertSame($registry, file_get_contents($root . '/generated/registry.php'));
            self::assertSame($original['app/Excluded.php'], file_get_contents($root . '/app/Excluded.php'));
        } finally {
            foreach (array_keys($original) as $path) {
                unlink($root . '/' . $path);
            }
            if (is_file($root . '/generated/registry.php')) {
                unlink($root . '/generated/registry.php');
            }
            rmdir($root . '/app');
            rmdir($root . '/generated');
            rmdir($root);
        }
    }

    #[DataProvider('registryStates')]
    #[CodeceptionDataProvider('registryStates')]
    public function testMultiFilePreviewMatchesAppliedBytesAndSecondPassIsClean(bool $existingRegistry): void
    {
        $root = sys_get_temp_dir() . '/semconv-project-' . bin2hex(random_bytes(8));
        mkdir($root);
        mkdir($root . '/app');
        mkdir($root . '/generated');
        $original = [
            'app/First.php' => "<?php\nclass First {\n public function value(): string { return 'shared_token'; }\n}\n",
            'app/Second.php' => "<?php\nclass Second {\n public function shared(): string { return 'shared_token'; }\n"
                . " public function other(): string { return 'other_token'; }\n}\n",
            'app/Unchanged.php' => "<?php\nclass Unchanged {}\n",
            'disenchant.json' => '{"version":1,"paths":["app"],"verification":{"syntax":true},'
                . '"semconv":{"enabled":true,"path":"generated/registry.php"}}',
        ];
        if ($existingRegistry) {
            $original['generated/registry.php'] = "<?php\nnamespace Generated;\ninterface SemConv {\n"
                . " public const string KEEP = 'preserved';\n}\n";
        }
        foreach ($original as $path => $content) {
            file_put_contents($root . '/' . $path, $content);
        }

        try {
            $capture = new class () implements SyntaxVerifierInterface {
                /** @var list<string> */
                public array $proposals = [];

                public function isSyntaxValid(string $content): bool
                {
                    $this->proposals[] = $content;

                    return new PhpSyntaxVerifier()->isSyntaxValid($content);
                }
            };
            $resolver = new ConfigurationResolver(
                new ConfigurationJsonDecoder(new Validator()),
                new ConfigurationDocumentFactory(),
                new ConfigurationPipeline(),
            );
            $arguments = [
                $resolver, ProductionSourceDiscovery::factory(), new SourceReader($root), new DisenchanterFactory(),
                $root, $root, new ResultFactory('text'), new ScopeConfigurationFactory(), [], new SourceLimits(),
                $capture,
            ];
            $check = new CheckUseCase(...$arguments)(new Request(CommandName::Check, config: 'disenchant.json'));
            self::assertSame(Status::Success, $check->status);
            $checkBytes = $capture->proposals;
            self::assertCount(3, $checkBytes);
            $capture->proposals = [];
            $dry = new FixUseCase(...$arguments)(
                new Request(CommandName::Fix, config: 'disenchant.json', dryRun: true),
            );
            self::assertSame(Status::Success, $dry->status);
            self::assertSame($checkBytes, $capture->proposals);

            [$checkExit, $checkOutput, $checkError] = ConsoleProcess::run($root, 'check', '--config=disenchant.json');
            self::assertSame(1, $checkExit, $checkError);
            self::assertStringContainsString('changes: 3', $checkOutput);
            [$dryExit, $dryOutput, $dryError] = ConsoleProcess::run(
                $root,
                'fix',
                '--dry-run',
                '--config=disenchant.json',
            );
            self::assertSame(1, $dryExit, $dryError);
            self::assertStringContainsString('changes: 3', $dryOutput);
            self::assertStringContainsString('applied: 0', $dryOutput);
            foreach ($original as $path => $content) {
                self::assertSame($content, file_get_contents($root . '/' . $path), $path);
            }
            if (!$existingRegistry) {
                self::assertFileDoesNotExist($root . '/generated/registry.php');
            }

            [$exit, $output, $error] = ConsoleProcess::run($root, 'fix', '--config=disenchant.json');
            self::assertSame(0, $exit, $error);
            self::assertStringContainsString('applied: 3', $output);
            $written = [];
            foreach (['app/First.php' => 'class First', 'app/Second.php' => 'class Second',
                'generated/registry.php' => 'interface SemConv'] as $path => $marker) {
                $matching = array_values(array_filter(
                    $checkBytes,
                    static fn (string $content): bool => str_contains($content, $marker),
                ));
                self::assertCount(1, $matching, $path);
                $written[$path] = file_get_contents($root . '/' . $path);
                self::assertSame($matching[0], $written[$path], $path);
            }
            $registry = (string) file_get_contents($root . '/generated/registry.php');
            if ($existingRegistry) {
                self::assertStringContainsString("KEEP = 'preserved'", $registry);
            }
            self::assertSame(1, substr_count($registry, 'const string SHARED_TOKEN'));
            self::assertStringContainsString("OTHER_TOKEN = 'other_token'", $registry);
            self::assertSame($original['app/Unchanged.php'], file_get_contents($root . '/app/Unchanged.php'));
            self::assertSame($original['disenchant.json'], file_get_contents($root . '/disenchant.json'));

            $consumer = <<<'PHP'
                spl_autoload_register(static function (string $class): void {
                    $paths = [
                        'First' => 'app/First.php',
                        'Second' => 'app/Second.php',
                        'Generated\\SemConv' => 'generated/registry.php',
                    ];
                    if (isset($paths[$class])) {
                        require $paths[$class];
                    }
                });
                echo json_encode([(new First())->value(), (new Second())->shared(), (new Second())->other()],
                    JSON_THROW_ON_ERROR);
                PHP;
            [$consumerExit, $consumerOutput, $consumerError] = ConsoleProcess::runProcess(
                [PHP_BINARY, '-r', $consumer],
                $root,
                [],
                60,
            );
            self::assertSame(0, $consumerExit, $consumerError);
            self::assertSame('["shared_token","shared_token","other_token"]', $consumerOutput);

            [$secondExit, $secondOutput, $secondError] = ConsoleProcess::run($root, 'fix', '--config=disenchant.json');
            self::assertSame(0, $secondExit, $secondError);
            self::assertStringContainsString('changes: 0', $secondOutput);
            [$cleanExit, $cleanOutput, $cleanError] = ConsoleProcess::run($root, 'check', '--config=disenchant.json');
            self::assertSame(0, $cleanExit, $cleanError);
            self::assertStringContainsString('changes: 0', $cleanOutput);
            foreach ($written as $path => $content) {
                self::assertSame($content, file_get_contents($root . '/' . $path), $path);
            }
        } finally {
            foreach (array_keys($original) as $path) {
                unlink($root . '/' . $path);
            }
            if (!$existingRegistry && is_file($root . '/generated/registry.php')) {
                unlink($root . '/generated/registry.php');
            }
            rmdir($root . '/app');
            rmdir($root . '/generated');
            rmdir($root);
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function registryStates(): iterable
    {
        yield 'new registry' => [false];
        yield 'existing registry' => [true];
    }
}
