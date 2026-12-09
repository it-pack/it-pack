<?php

declare(strict_types=1);

namespace Tests\Integration;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use ItPack\DisenchantIt\Adapter\Naming\DictionaryNameResolver;
use ItPack\DisenchantIt\Factory\DisenchanterFactory;
use ItPack\DisenchantIt\ValueObject\Naming\NamePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ConsoleProcess;

final class NamingSemConvGuardTest extends TestCase
{
    public function testNonPhpConsumerCannotBeChangedByRegistryCreation(): void
    {
        $root = sys_get_temp_dir() . '/naming-semconv-inc-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php\nclass Example {\n function x() { return 'private_token'; }\n}\n";
        $consumer = "<?php return \\Generated\\SemConv::TOKEN;\n";
        file_put_contents($root . '/source.php', $source);
        file_put_contents($root . '/consumer.inc', $consumer);
        file_put_contents($root . '/disenchant.json', json_encode([
            'version' => 1, 'paths' => ['source.php'],
            'dictionary' => ['private_token' => 'TOKEN'],
            'semconv' => ['enabled' => true, 'path' => 'registry.php'],
        ], JSON_THROW_ON_ERROR));
        try {
            [$check] = ConsoleProcess::run($root, 'check');
            [$dry] = ConsoleProcess::run($root, 'fix', '--dry-run');
            [$fix] = ConsoleProcess::run($root, 'fix');
            self::assertSame(3, $check);
            self::assertSame(3, $dry);
            self::assertSame(3, $fix);
            self::assertSame($source, file_get_contents($root . '/source.php'));
            self::assertSame($consumer, file_get_contents($root . '/consumer.inc'));
            self::assertFileDoesNotExist($root . '/registry.php');
        } finally {
            unlink($root . '/source.php');
            unlink($root . '/consumer.inc');
            unlink($root . '/disenchant.json');
            rmdir($root);
        }
    }

    /** @return array<string, array{string, bool}> */
    public static function unsafeReferences(): array
    {
        return [
            'selected static alias' => [
                'use Generated\\SemConv as Registry; class X { const X = Registry::TOKEN; }',
                true,
            ],
            'excluded static alias' => [
                'use Generated\\SemConv as Registry; class X { const X = Registry::TOKEN; }',
                false,
            ],
            'excluded dynamic class' => ['class X { function x($c) { return $c::TOKEN; } }', false],
            'selected dynamic name' => ['class X { function x($c, $n) { return $c::{$n}; } }', true],
            'excluded constant function' => ['class X { function x($n) { return constant($n); } }', false],
            'excluded dynamic construction' => ['class X { function x($c) { return new $c(); } }', false],
            'excluded include' => ['class X { function x($p) { include $p; } }', false],
        ];
    }

    #[DataProvider('unsafeReferences')]
    #[CodeceptionDataProvider('unsafeReferences')]
    public function testUnresolvedReferencesBlockRegistryAddition(string $expression, bool $selected): void
    {
        $root = sys_get_temp_dir() . '/naming-semconv-unsafe-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php\nclass Example {\n function x() { return 'private_token'; }\n}\n";
        $unsafe = "<?php\n" . $expression . "\n";
        file_put_contents($root . '/source.php', $source);
        file_put_contents($root . '/unsafe.php', $unsafe);
        file_put_contents($root . '/disenchant.json', json_encode([
            'version' => 1, 'paths' => $selected ? ['source.php', 'unsafe.php'] : ['source.php'],
            'dictionary' => ['private_token' => 'TOKEN'],
            'semconv' => ['enabled' => true, 'path' => 'registry.php'],
        ], JSON_THROW_ON_ERROR));
        try {
            [$fix] = ConsoleProcess::run($root, 'fix');
            self::assertSame(3, $fix);
            self::assertSame($source, file_get_contents($root . '/source.php'));
            self::assertSame($unsafe, file_get_contents($root . '/unsafe.php'));
            self::assertFileDoesNotExist($root . '/registry.php');
        } finally {
            unlink($root . '/source.php');
            unlink($root . '/unsafe.php');
            unlink($root . '/disenchant.json');
            rmdir($root);
        }
    }

    public function testExistingUnchangedRegistrySupportsNamingAndDictionary(): void
    {
        $root = sys_get_temp_dir() . '/naming-semconv-existing-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php\nclass Example {\n public function value(): string { return 'private_token'; }\n}\n";
        $registry = DisenchanterFactory::create(
            namePolicy: new NamePolicy(prefix: 'APP_'),
            dictionary: DictionaryNameResolver::create(['private_token' => 'TOKEN']),
            flagSets: false,
            backedEnums: false,
        )->build()->rewriteWithSemConv($source)->semconvSource;
        file_put_contents($root . '/source.php', $source);
        file_put_contents($root . '/registry.php', $registry);
        file_put_contents($root . '/disenchant.json', json_encode([
            'version' => 1, 'paths' => ['source.php'],
            'naming' => ['prefix' => 'APP_'], 'dictionary' => ['private_token' => 'TOKEN'],
            'promotion' => ['flagSets' => false, 'backedEnums' => false],
            'semconv' => ['enabled' => true, 'path' => 'registry.php'],
        ], JSON_THROW_ON_ERROR));
        try {
            [$check] = ConsoleProcess::run($root, 'check');
            [$dry] = ConsoleProcess::run($root, 'fix', '--dry-run');
            self::assertSame(1, $check);
            self::assertSame(1, $dry);
            self::assertSame($source, file_get_contents($root . '/source.php'));
            self::assertSame($registry, file_get_contents($root . '/registry.php'));
            [$fix] = ConsoleProcess::run($root, 'fix');
            self::assertSame(0, $fix);
            self::assertStringContainsString(
                '\\Generated\\SemConv::APP_TOKEN',
                (string) file_get_contents($root . '/source.php'),
            );
            self::assertSame($registry, file_get_contents($root . '/registry.php'));
            [$clean] = ConsoleProcess::run($root, 'check');
            self::assertSame(0, $clean);
        } finally {
            unlink($root . '/source.php');
            unlink($root . '/registry.php');
            unlink($root . '/disenchant.json');
            rmdir($root);
        }
    }

    /** @return array<string, array{0: string, 1: bool, 2: array{dictionary?: array<string, string>, naming?: array{prefix?: string, suffix?: string, casing?: string}}}> */
    public static function registryCases(): array
    {
        return [
            'dictionary, new php registry' => [
                'registry.php',
                false,
                ['dictionary' => ['private_token' => 'TOKEN']],
            ],
            'dictionary, existing php registry' => [
                'registry.php',
                true,
                ['dictionary' => ['private_token' => 'TOKEN']],
            ],
            'dictionary, new non-php registry' => [
                'registry.data',
                false,
                ['dictionary' => ['private_token' => 'TOKEN']],
            ],
            'dictionary, existing non-php registry' => [
                'registry.data',
                true,
                ['dictionary' => ['private_token' => 'TOKEN']],
            ],
            'naming, new php registry' => [
                'registry.php',
                false,
                ['naming' => ['prefix' => 'CUSTOM_']],
            ],
            'naming, existing non-php registry' => [
                'registry.data',
                true,
                ['naming' => ['prefix' => 'CUSTOM_']],
            ],
        ];
    }

    #[DataProvider('registryCases')]
    #[CodeceptionDataProvider('registryCases')]
    public function testExistingRegistryReferenceCannotChangeBehavior(
        string $path,
        bool $existing,
        mixed $naming,
    ): void {
        /** @var array{dictionary?: array<string, string>, naming?: array{prefix?: string, suffix?: string, casing?: string}} $naming */
        $root = sys_get_temp_dir() . '/naming-semconv-guard-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php\nclass Example {\n private const string OLD = \\Generated\\SemConv::TOKEN;\n"
            . " public function value(): string { return 'private_token'; }\n}\n";
        $registry = "<?php\nnamespace Generated;\ninterface SemConv { public const string KEEP = 'keep'; }\n";
        $unselected = "<?php\nclass Unselected { public const string VALUE = \\Generated\\SemConv::TOKEN; }\n";
        file_put_contents($root . '/source.php', $source);
        file_put_contents($root . '/unselected.php', $unselected);
        file_put_contents($root . '/disenchant.json', json_encode([
            'version' => 1, 'paths' => ['source.php'], ...$naming,
            'semconv' => ['enabled' => true, 'path' => $path],
        ], JSON_THROW_ON_ERROR));
        if ($existing) {
            file_put_contents($root . '/' . $path, $registry);
        }
        try {
            [$check] = ConsoleProcess::run($root, 'check');
            [$dry] = ConsoleProcess::run($root, 'fix', '--dry-run');
            [$fix] = ConsoleProcess::run($root, 'fix');
            self::assertSame(3, $check);
            self::assertSame(3, $dry);
            self::assertSame(3, $fix);
            self::assertSame($source, file_get_contents($root . '/source.php'));
            self::assertSame($unselected, file_get_contents($root . '/unselected.php'));
            if ($existing) {
                self::assertSame($registry, file_get_contents($root . '/' . $path));
            } else {
                self::assertFileDoesNotExist($root . '/' . $path);
            }
        } finally {
            unlink($root . '/source.php');
            unlink($root . '/unselected.php');
            unlink($root . '/disenchant.json');
            if (is_file($root . '/' . $path)) {
                unlink($root . '/' . $path);
            }
            rmdir($root);
        }
    }
}
