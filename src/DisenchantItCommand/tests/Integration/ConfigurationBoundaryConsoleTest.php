<?php

declare(strict_types=1);

namespace Tests\Integration;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use ItPack\DisenchantIt\Factory\DisenchanterFactory;
use ItPack\DisenchantIt\ValueObject\Naming\NamePolicy;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ConsoleProcess;

final class ConfigurationBoundaryConsoleTest extends TestCase
{
    public function testNamingAndDictionaryAreAppliedWithoutExecutingSource(): void
    {
        $root = sys_get_temp_dir() . '/config-naming-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php\nthrow new \\Exception('source executed');\nclass Example {\n"
            . " public function value(): string { return 'private.token'; }\n}\n";
        $config = '{"version":1,"naming":{"prefix":"APP_"},"dictionary":{"private.token":"TOKEN"}}';
        file_put_contents($root . '/source.php', $source);
        file_put_contents($root . '/settings.json', $config);

        try {
            [$detect, , $error] = ConsoleProcess::run($root, 'detect', '--config=settings.json', 'source.php');
            self::assertSame(0, $detect, $error);
            [$check, , $error] = ConsoleProcess::run($root, 'check', '--config=settings.json', 'source.php');
            self::assertSame(1, $check, $error);
            [$dry, , $error] = ConsoleProcess::run($root, 'fix', '--dry-run', '--config=settings.json', 'source.php');
            self::assertSame(1, $dry, $error);
            self::assertSame($source, file_get_contents($root . '/source.php'));
            [$fix, , $error] = ConsoleProcess::run($root, 'fix', '--config=settings.json', 'source.php');
            self::assertSame(0, $fix, $error);
            self::assertStringContainsString('APP_TOKEN', (string) file_get_contents($root . '/source.php'));
            [$again, , $error] = ConsoleProcess::run($root, 'check', '--config=settings.json', 'source.php');
            self::assertSame(0, $again, $error);
            self::assertSame($config, file_get_contents($root . '/settings.json'));
        } finally {
            unlink($root . '/settings.json');
            unlink($root . '/source.php');
            rmdir($root);
        }
    }

    public function testNamingFailsClosedForUnresolvedParentWithoutWriting(): void
    {
        $root = sys_get_temp_dir() . '/config-inventory-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php\nclass Example extends MissingParent {\n"
            . " public function value(): string { return 'private_token'; }\n}\n";
        file_put_contents($root . '/source.php', $source);
        file_put_contents($root . '/settings.json', '{"version":1,"naming":{"prefix":"APP_"}}');
        try {
            [$exit, , $error] = ConsoleProcess::run($root, 'fix', '--config=settings.json', 'source.php');
            self::assertNotSame(0, $exit, $error);
            self::assertSame($source, file_get_contents($root . '/source.php'));
        } finally {
            unlink($root . '/settings.json');
            unlink($root . '/source.php');
            rmdir($root);
        }
    }

    public function testNamingPreflightRejectsProposedInheritedCollision(): void
    {
        $root = sys_get_temp_dir() . '/config-collision-' . bin2hex(random_bytes(8));
        mkdir($root);
        $parent = "<?php\nclass ParentType {\n public function value(): string { return 'private_token'; }\n}\n";
        $child = "<?php\nclass ChildType extends ParentType {\n private const APP_TOKEN = 'existing';\n}\n";
        file_put_contents($root . '/parent.php', $parent);
        file_put_contents($root . '/child.php', $child);
        file_put_contents($root . '/settings.json', '{"version":1,"dictionary":{"private_token":"APP_TOKEN"}}');
        try {
            [$exit, , $error] = ConsoleProcess::run($root, 'fix', '--config=settings.json', 'parent.php', 'child.php');
            self::assertNotSame(0, $exit, $error);
            self::assertSame($parent, file_get_contents($root . '/parent.php'));
            self::assertSame($child, file_get_contents($root . '/child.php'));
        } finally {
            unlink($root . '/settings.json');
            unlink($root . '/parent.php');
            unlink($root . '/child.php');
            rmdir($root);
        }
    }

    public function testNamingPreservesExistingInheritedOverride(): void
    {
        $root = sys_get_temp_dir() . '/config-existing-override-' . bin2hex(random_bytes(8));
        mkdir($root);
        $parent = "<?php\nclass ParentType { public const string EXISTING = 'parent'; }\n";
        $child = "<?php\nclass ChildType extends ParentType {\n"
            . " public const string EXISTING = 'child';\n"
            . " public function value(): string { return 'private_token'; }\n}\n";
        file_put_contents($root . '/parent.php', $parent);
        file_put_contents($root . '/child.php', $child);
        file_put_contents($root . '/settings.json', '{"version":1,"dictionary":{"private_token":"APP_TOKEN"}}');
        try {
            [$check] = ConsoleProcess::run($root, 'check', '--config=settings.json', 'child.php');
            self::assertSame(1, $check);
            self::assertSame($child, file_get_contents($root . '/child.php'));
            [$fix] = ConsoleProcess::run($root, 'fix', '--config=settings.json', 'child.php');
            self::assertSame(0, $fix);
            self::assertSame($parent, file_get_contents($root . '/parent.php'));
            $rewritten = (string) file_get_contents($root . '/child.php');
            self::assertStringContainsString("public const string EXISTING = 'child';", $rewritten);
            self::assertStringContainsString("private const string APP_TOKEN = 'private_token';", $rewritten);
            [$clean] = ConsoleProcess::run($root, 'check', '--config=settings.json', 'child.php');
            self::assertSame(0, $clean);
        } finally {
            unlink($root . '/settings.json');
            unlink($root . '/parent.php');
            unlink($root . '/child.php');
            rmdir($root);
        }
    }

    public function testExcludedSourcesAreInventoriedButNotChanged(): void
    {
        $root = sys_get_temp_dir() . '/config-excluded-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php\nclass Example {\n public function value(): string { return 'private_token'; }\n}\n";
        $excluded = "<?php\nclass Other { public function value(): string { return 'untouched_token'; } }\n";
        file_put_contents($root . '/source.php', $source);
        file_put_contents($root . '/excluded.php', $excluded);
        file_put_contents($root . '/settings.json', json_encode([
            'version' => 1, 'paths' => ['.'], 'exclude' => ['excluded.php'],
            'dictionary' => ['private_token' => 'CUSTOM_TOKEN'],
        ], JSON_THROW_ON_ERROR));
        try {
            [$exit, , $error] = ConsoleProcess::run($root, 'fix', '--config=settings.json');
            self::assertSame(0, $exit, $error);
            self::assertStringContainsString('CUSTOM_TOKEN', (string) file_get_contents($root . '/source.php'));
            self::assertSame($excluded, file_get_contents($root . '/excluded.php'));
        } finally {
            unlink($root . '/settings.json');
            unlink($root . '/source.php');
            unlink($root . '/excluded.php');
            rmdir($root);
        }
    }

    /** @return array<string, array{list<string>}> */
    public static function omittedChildSelections(): array
    {
        return [
            'excluded child' => [['--exclude=child.php', '.']],
            'selected parent only' => [['parent.php']],
        ];
    }

    /** @param list<string> $selection */
    #[DataProvider('omittedChildSelections')]
    #[CodeceptionDataProvider('omittedChildSelections')]
    public function testOmittedChildCollisionPreventsAllWrites(array $selection): void
    {
        $root = sys_get_temp_dir() . '/config-root-inventory-' . bin2hex(random_bytes(8));
        mkdir($root);
        $parent = "<?php\nclass ParentType {\n public function value(): string { return 'private_token'; }\n}\n";
        $child = "<?php\nclass ChildType extends ParentType {\n private const APP_TOKEN = 'existing';\n}\n";
        file_put_contents($root . '/parent.php', $parent);
        file_put_contents($root . '/child.php', $child);
        file_put_contents($root . '/settings.json', '{"version":1,"dictionary":{"private_token":"APP_TOKEN"}}');
        try {
            [$check] = ConsoleProcess::run($root, 'check', '--config=settings.json', ...$selection);
            [$fix] = ConsoleProcess::run($root, 'fix', '--config=settings.json', ...$selection);
            self::assertSame(3, $check);
            self::assertSame(3, $fix);
            self::assertSame($parent, file_get_contents($root . '/parent.php'));
            self::assertSame($child, file_get_contents($root . '/child.php'));
        } finally {
            unlink($root . '/settings.json');
            unlink($root . '/parent.php');
            unlink($root . '/child.php');
            rmdir($root);
        }
    }

    public function testUnresolvedExcludedDeclarationFailsClosed(): void
    {
        $root = sys_get_temp_dir() . '/config-root-unresolved-' . bin2hex(random_bytes(8));
        mkdir($root);
        $parent = "<?php\nclass ParentType {\n public function value(): string { return 'private_token'; }\n}\n";
        $excluded = "<?php\nclass Other extends MissingParent {}\n";
        file_put_contents($root . '/parent.php', $parent);
        file_put_contents($root . '/excluded.php', $excluded);
        file_put_contents($root . '/settings.json', '{"version":1,"naming":{"prefix":"APP_"}}');
        try {
            [$exit] = ConsoleProcess::run($root, 'fix', '--config=settings.json', 'parent.php');
            self::assertNotSame(0, $exit);
            self::assertSame($parent, file_get_contents($root . '/parent.php'));
            self::assertSame($excluded, file_get_contents($root . '/excluded.php'));
        } finally {
            unlink($root . '/settings.json');
            unlink($root . '/parent.php');
            unlink($root . '/excluded.php');
            rmdir($root);
        }
    }

    public function testUnsafeOmittedRootEntryFailsClosed(): void
    {
        $root = sys_get_temp_dir() . '/config-root-link-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php\nclass Example {\n public function value(): string { return 'private_token'; }\n}\n";
        file_put_contents($root . '/source.php', $source);
        file_put_contents($root . '/settings.json', '{"version":1,"naming":{"prefix":"APP_"}}');
        symlink($root . '/source.php', $root . '/omitted.php');
        try {
            [$exit] = ConsoleProcess::run($root, 'fix', '--config=settings.json', 'source.php');
            self::assertNotSame(0, $exit);
            self::assertSame($source, file_get_contents($root . '/source.php'));
        } finally {
            unlink($root . '/omitted.php');
            unlink($root . '/settings.json');
            unlink($root . '/source.php');
            rmdir($root);
        }
    }

    public function testExcludedTypeCollidingWithGeneratedEnumPreventsWrites(): void
    {
        $root = sys_get_temp_dir() . '/config-root-enum-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php\nclass Order {\n public function status(bool \$open): string {\n"
            . "  \$status = 'new';\n  if (!\$open) { \$status = 'closed'; }\n  return \$status;\n }\n}\n";
        $excluded = "<?php\nenum Status: string { case Existing = 'existing'; }\n";
        $sdk = DisenchanterFactory::createWithScope(
            new DisenchantScope(),
            namePolicy: new NamePolicy(prefix: 'APP_'),
        )->build();
        self::assertStringContainsString('enum Status:', $sdk->rewrite($source, relativePath: 'source.php'));
        file_put_contents($root . '/source.php', $source);
        file_put_contents($root . '/excluded.php', $excluded);
        file_put_contents($root . '/settings.json', '{"version":1,"naming":{"prefix":"APP_"}}');
        try {
            [$exit] = ConsoleProcess::run($root, 'fix', '--config=settings.json', 'source.php');
            self::assertSame(3, $exit);
            self::assertSame($source, file_get_contents($root . '/source.php'));
            self::assertSame($excluded, file_get_contents($root . '/excluded.php'));
        } finally {
            unlink($root . '/settings.json');
            unlink($root . '/source.php');
            unlink($root . '/excluded.php');
            rmdir($root);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function structuralConflicts(): iterable
    {
        yield 'paths object' => ['{"version":1,"paths":{},"exclude":["secret-exclusion"]}'];
        yield 'exclude object' => ['{"version":1,"paths":["source.php"],"exclude":{}}'];
        yield 'promotion array' => ['{"version":1,"paths":["source.php"],"promotion":[]}'];
        yield 'output array' => ['{"version":1,"paths":["source.php"],"output":[]}'];
    }

    #[DataProvider('structuralConflicts')]
    #[CodeceptionDataProvider('structuralConflicts')]
    public function testStructuralConflictsAreRejectedDespiteExplicitOverrides(string $config): void
    {
        $root = sys_get_temp_dir() . '/config-boundary-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = "<?php class Example { public function value(): string { return 'private_token'; } }";
        file_put_contents($root . '/source.php', $source);

        try {
            file_put_contents($root . '/settings.json', $config);
            [$exit, $stdout, $stderr] = ConsoleProcess::run(
                $root,
                'detect',
                '--config=settings.json',
                '--format=json',
                '--exclude=other.php',
                'source.php',
            );
            self::assertSame(2, $exit);
            self::assertSame("The configuration is invalid.\n", $stderr);
            $result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($result);
            self::assertSame('invalid', $result['status']);
            self::assertSame([], $result['findings']);
            self::assertStringNotContainsString($root, $stdout . $stderr);
            self::assertStringNotContainsString('secret-exclusion', $stdout . $stderr);
            self::assertStringNotContainsString('private_token', $stdout . $stderr);
            self::assertSame($source, file_get_contents($root . '/source.php'));
            self::assertSame($config, file_get_contents($root . '/settings.json'));
        } finally {
            unlink($root . '/settings.json');
            unlink($root . '/source.php');
            rmdir($root);
        }
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function pathBases(): iterable
    {
        yield 'file' => [[], 'config/file.php'];
        yield 'cli' => [['cli.php'], 'cli.php'];
    }

    /** @param list<string> $arguments */
    #[DataProvider('pathBases')]
    #[CodeceptionDataProvider('pathBases')]
    public function testFileAndCliPathsUseTheirRespectiveBases(array $arguments, string $expectedPath): void
    {
        $root = sys_get_temp_dir() . '/config-bases-' . bin2hex(random_bytes(8));
        mkdir($root);
        mkdir($root . '/config');
        $source = "<?php class Example { public function value(): string { return 'private_token'; } }";
        file_put_contents($root . '/config/file.php', $source);
        file_put_contents($root . '/cli.php', $source);
        $config = '{"version":1,"paths":["file.php"],"output":{"format":"json"}}';
        file_put_contents($root . '/config/settings.json', $config);

        try {
            [$exit, $stdout, $stderr] = ConsoleProcess::run(
                $root,
                'detect',
                '--config=config/settings.json',
                '--format=json',
                ...$arguments,
            );
            self::assertSame(0, $exit, $stderr);
            self::assertSame('', $stderr);
            $result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($result);
            self::assertIsArray($result['findings']);
            self::assertNotEmpty($result['findings']);
            foreach ($result['findings'] as $finding) {
                self::assertIsArray($finding);
                self::assertSame($expectedPath, $finding['path']);
            }
            self::assertStringNotContainsString($root, $stdout);
            self::assertStringNotContainsString('private_token', $stdout);
            self::assertSame($source, file_get_contents($root . '/config/file.php'));
            self::assertSame($source, file_get_contents($root . '/cli.php'));
            self::assertSame($config, file_get_contents($root . '/config/settings.json'));
        } finally {
            unlink($root . '/config/settings.json');
            unlink($root . '/config/file.php');
            unlink($root . '/cli.php');
            rmdir($root . '/config');
            rmdir($root);
        }
    }
}
