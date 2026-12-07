<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit;

use Codeception\Test\Unit;
use InvalidArgumentException;
use ItPack\DisenchantIt\Adapter\Naming\ConstantNameResolver;
use ItPack\DisenchantIt\Adapter\Naming\DictionaryNameResolver;
use ItPack\DisenchantIt\Exception\ConstantNameCollisionException;
use ItPack\DisenchantIt\Factory\DisenchanterFactory;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralKind;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralRole;
use ItPack\DisenchantIt\ValueObject\Literal\StringLiteral;
use ItPack\DisenchantIt\ValueObject\Naming\NameCasing;
use ItPack\DisenchantIt\ValueObject\Naming\NamePolicy;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScope;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(NamePolicy::class)]
final class Phase5NamingPolicyTest extends Unit
{
    private function stringLiteral(string $value): StringLiteral
    {
        return new StringLiteral(
            value: $value,
            line: 1,
            role: LiteralRole::Unclassified,
            className: 'C',
            methodName: 'a',
            kind: LiteralKind::String->value,
        );
    }

    public function testDictionaryOverrideWinsOverGenerator(): void
    {
        $resolver = ConstantNameResolver::create(
            dictionary: DictionaryNameResolver::create(['admin-user' => 'ADMIN_ACCOUNT']),
        );

        $this->assertSame('ADMIN_ACCOUNT', $resolver->resolve($this->stringLiteral('admin-user')));
    }

    public function testUnknownLiteralFallsBackToGenerator(): void
    {
        $resolver = ConstantNameResolver::create(
            dictionary: DictionaryNameResolver::create(['other' => 'OTHER_CONST']),
        );

        $this->assertSame('ADMIN_USER', $resolver->resolve($this->stringLiteral('admin-user')));
    }

    public function testPolicyCasingAppliedToGeneratedName(): void
    {
        $resolver = ConstantNameResolver::create(
            policy: new NamePolicy(casing: NameCasing::LowerSnake),
        );

        $this->assertSame('admin_user', $resolver->resolve($this->stringLiteral('admin-user')));
    }

    public function testPolicyPrefixAndSuffixAndCasingAppliedToDictionaryName(): void
    {
        $resolver = ConstantNameResolver::create(
            policy: new NamePolicy(prefix: 'APP_', suffix: '_C', casing: NameCasing::UpperSnake),
            dictionary: DictionaryNameResolver::create(['admin-user' => 'adminAccount']),
        );

        $this->assertSame('APP_ADMINACCOUNT_C', $resolver->resolve($this->stringLiteral('admin-user')));
    }

    public function testDisenchanterAppliesDictionaryAndPolicyEndToEnd(): void
    {
        $disenchanter = DisenchanterFactory::create(
            namePolicy: new NamePolicy(prefix: 'APP_'),
            dictionary: DictionaryNameResolver::create(['admin-user' => 'ADMIN_ACCOUNT']),
        )->build();

        $code = <<<'PHP'
            <?php
            class C {
                public function a(): string { return 'admin-user'; }
                public function b(): string { return 'admin-user'; }
            }
            PHP;

        $rewritten = $disenchanter->rewrite($code);

        $this->assertSame('APP_ADMIN_ACCOUNT', $disenchanter->detect($code)['admin-user']->constantName);
        $this->assertStringContainsString("private const string APP_ADMIN_ACCOUNT = 'admin-user';", $rewritten);
        $this->assertStringContainsString('self::APP_ADMIN_ACCOUNT', $rewritten);
    }

    public function testScopedCompositionCombinesNamingAndExclusions(): void
    {
        $disenchanter = DisenchanterFactory::createWithScope(
            new DisenchantScope(includePaths: ['src/**'], excludeLiteralValues: ['blocked-value']),
            namePolicy: new NamePolicy(prefix: 'APP_', casing: NameCasing::LowerSnake),
            dictionary: DictionaryNameResolver::create(['admin-user' => 'ACCOUNT']),
            flagSets: false,
            backedEnums: false,
        )->build();
        $code = <<<'PHP'
            <?php
            class C {
                public function a(): string { return 'admin-user'; }
                public function b(): string { return 'admin-user'; }
                public function c(): string { return 'blocked-value'; }
            }
            PHP;

        $candidates = $disenchanter->detect($code, 'src/C.php');
        $this->assertSame('APP_account', $candidates['admin-user']->constantName);
        $this->assertArrayNotHasKey('blocked-value', $candidates);
        $this->assertSame([], $disenchanter->detect($code, 'tests/C.php'));
        $this->assertSame($code, $disenchanter->rewrite($code, 1, 'tests/C.php'));

        $rewritten = $disenchanter->rewrite($code, 1, 'src/C.php');
        $this->assertStringContainsString("private const string APP_account = 'admin-user';", $rewritten);
        $this->assertStringContainsString("return 'blocked-value';", $rewritten);
        $this->assertSame($rewritten, $disenchanter->rewrite($rewritten, 1, 'src/C.php'));
    }

    public function testDefaultAndScopedFactoriesHaveParityWithNamingOptions(): void
    {
        $policy = new NamePolicy(prefix: 'APP_');
        $dictionary = DictionaryNameResolver::create(['admin-user' => 'ACCOUNT']);
        $default = DisenchanterFactory::create(
            namePolicy: $policy,
            dictionary: $dictionary,
            flagSets: false,
            backedEnums: false,
        )->build();
        $scoped = DisenchanterFactory::createWithScope(
            DisenchantScope::default(),
            namePolicy: $policy,
            dictionary: $dictionary,
            flagSets: false,
            backedEnums: false,
        )->build();
        $code = <<<'PHP'
            <?php
            class C {
                public function a(): string { return 'admin-user'; }
                public function b(): string { return 'admin-user'; }
            }
            PHP;

        foreach (['src/C.php', 'tests/C.php'] as $path) {
            $this->assertEquals($default->detect($code, $path), $scoped->detect($code, $path));
            $this->assertSame($default->rewrite($code, 1, $path), $scoped->rewrite($code, 1, $path));
        }
    }

    /** @dataProvider rewriteModes */
    public function testDictionaryCollisionIsRejectedDuringRewrite(bool $dryRun): void
    {
        $disenchanter = DisenchanterFactory::create(
            dictionary: DictionaryNameResolver::create(['alpha' => 'SHARED', 'beta' => 'SHARED']),
            flagSets: false,
            backedEnums: false,
        )->build();
        $code = <<<'PHP'
            <?php
            class C {
                public function a(): string { return 'alpha'; }
                public function b(): string { return 'beta'; }
            }
            PHP;

        $this->expectException(ConstantNameCollisionException::class);
        $disenchanter->rewrite($code, dryRun: $dryRun);
    }

    public static function rewriteModes(): array
    {
        return [[false], [true]];
    }

    /** @dataProvider invalidNames */
    public function testInvalidResolvedNamesAreRejected(string $name): void
    {
        $resolver = ConstantNameResolver::create(dictionary: DictionaryNameResolver::create(['admin' => $name]));

        $this->expectException(InvalidArgumentException::class);
        $resolver->resolve($this->stringLiteral('admin'));
    }

    public static function invalidNames(): array
    {
        return [[''], ['1NAME'], ['BAD-NAME'], ['NAME;'], ['class'], ['CLASS']];
    }

    public function testInvalidPolicyOutputIsRejected(): void
    {
        $resolver = ConstantNameResolver::create(policy: new NamePolicy(prefix: 'bad-'));

        $this->expectException(InvalidArgumentException::class);
        $resolver->resolve($this->stringLiteral('admin'));
    }

    /** @dataProvider rewriteModes */
    public function testPolicyCasingCollisionIsRejectedDuringRewrite(bool $dryRun): void
    {
        $disenchanter = DisenchanterFactory::createWithScope(
            DisenchantScope::default(),
            namePolicy: new NamePolicy(casing: NameCasing::UpperSnake),
            dictionary: DictionaryNameResolver::create(['alpha' => 'same', 'beta' => 'SAME']),
            flagSets: false,
            backedEnums: false,
        )->build();
        $code = <<<'PHP'
            <?php
            class C {
                public function a(): string { return 'alpha'; }
                public function b(): string { return 'beta'; }
            }
            PHP;

        $this->expectException(ConstantNameCollisionException::class);
        $disenchanter->rewrite($code, dryRun: $dryRun);
    }
}
