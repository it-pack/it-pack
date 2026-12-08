<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Factory;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\Naming\DictionaryNameResolver;
use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantIt\Exception\MixedConstantGroupException;
use ItPack\DisenchantIt\Factory\DisenchanterFactory;
use ItPack\DisenchantIt\ValueObject\Naming\NameCasing;
use ItPack\DisenchantIt\ValueObject\Naming\NamePolicy;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScope;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(DisenchanterFactory::class)]
final class DisenchanterFactoryTest extends Unit
{
    public function testCreateBuildsFactory(): void
    {
        $factory = DisenchanterFactory::create();

        $this->assertInstanceOf(DisenchanterFactory::class, $factory);
    }

    public function testCreateWithConvertFqcnToClassConst(): void
    {
        $factory = DisenchanterFactory::create(convertFqcnToClassConst: true);

        $this->assertInstanceOf(DisenchanterFactory::class, $factory);
    }

    public function testBuildReturnsDisenchanter(): void
    {
        $factory = DisenchanterFactory::create();

        $this->assertInstanceOf(DisenchanterInterface::class, $factory->build());
    }

    public function testCreateWithScopeUsesDefaultScope(): void
    {
        $factory = DisenchanterFactory::createWithScope(DisenchantScope::default());

        $this->assertInstanceOf(DisenchanterFactory::class, $factory);
        $this->assertInstanceOf(DisenchanterInterface::class, $factory->build());
    }

    public function testDefaultFactoryMatchesDefaultScopedFactoryAcrossOperations(): void
    {
        $code = <<<'PHP'
            <?php
            class Example
            {
                public function value(): string { return 'shared_token'; }
            }
            PHP;
        $existing = "<?php\nnamespace Generated;\ninterface SemConv {\n"
            . " public const string KEEP = 'preserved';\n}\n";
        $default = DisenchanterFactory::create()->build();
        $scoped = DisenchanterFactory::createWithScope(DisenchantScope::default())->build();

        self::assertNotEmpty($default->detect($code, 'src/Example.php'));
        self::assertEquals($default->detect($code, 'src/Example.php'), $scoped->detect($code, 'src/Example.php'));
        self::assertSame([], $default->detect($code, 'tests/Example.php'));
        self::assertSame([], $scoped->detect($code, 'tests/Example.php'));
        $rewritten = $default->rewrite($code, relativePath: 'src/Example.php');
        self::assertStringContainsString('self::SHARED_TOKEN', $rewritten);
        self::assertSame($rewritten, $scoped->rewrite($code, relativePath: 'src/Example.php'));
        self::assertSame($rewritten, $scoped->rewrite($rewritten, relativePath: 'src/Example.php'));

        $result = $default->rewriteWithSemConv(
            $code,
            existingSemConvSource: $existing,
            relativePath: 'src/Example.php',
        );
        $scopedResult = $scoped->rewriteWithSemConv(
            $code,
            existingSemConvSource: $existing,
            relativePath: 'src/Example.php',
        );
        self::assertStringContainsString('SemConv::SHARED_TOKEN', $result->code);
        self::assertStringContainsString("KEEP = 'preserved'", $result->semconvSource);
        self::assertSame($result->code, $scopedResult->code);
        self::assertSame($result->semconvSource, $scopedResult->semconvSource);
    }

    public function testNamingPolicyAndDictionaryApplyToDetectionAndRewrite(): void
    {
        $code = <<<'PHP'
            <?php
            class Example
            {
                public function value(): string
                {
                    return 'active';
                }
            }
            PHP;
        $disenchanter = DisenchanterFactory::createWithScope(
            new DisenchantScope(),
            namePolicy: new NamePolicy('STATE_', '', NameCasing::UpperSnake),
            dictionary: DictionaryNameResolver::create(['active' => 'enabled']),
        )->build();

        self::assertSame('STATE_ENABLED', $disenchanter->detect($code)['active']->constantName);
        self::assertStringContainsString('self::STATE_ENABLED', $disenchanter->rewrite($code));
    }

    public function testDefaultAndScopedFactoriesApplyNamingIdentically(): void
    {
        $code = <<<'PHP'
            <?php
            class Example
            {
                public function value(): string { return 'active'; }
            }
            PHP;
        $policy = new NamePolicy('STATE_', '_VALUE', NameCasing::UpperSnake);
        $dictionary = DictionaryNameResolver::create(['active' => 'enabled']);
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

        self::assertSame('STATE_ENABLED_VALUE', $default->detect($code)['active']->constantName);
        self::assertSame('STATE_ENABLED_VALUE', $scoped->detect($code)['active']->constantName);
        $rewritten = $default->rewrite($code);
        self::assertStringContainsString("private const string STATE_ENABLED_VALUE = 'active';", $rewritten);
        self::assertSame($rewritten, $scoped->rewrite($code));
        self::assertSame($rewritten, $scoped->rewrite($rewritten));
    }

    public function testScopedLiteralExclusionAppliesAlongsideNaming(): void
    {
        $code = <<<'PHP'
            <?php
            class Example
            {
                public function a(): string { return 'active'; }
                public function b(): string { return 'ignored'; }
            }
            PHP;
        $disenchanter = DisenchanterFactory::createWithScope(
            new DisenchantScope(excludeLiteralValues: ['ignored']),
            namePolicy: new NamePolicy(prefix: 'STATE_'),
            dictionary: DictionaryNameResolver::create(['active' => 'ENABLED', 'ignored' => 'EXCLUDED']),
            flagSets: false,
            backedEnums: false,
        )->build();

        $detected = $disenchanter->detect($code);
        self::assertSame('STATE_ENABLED', $detected['active']->constantName);
        self::assertArrayNotHasKey('ignored', $detected);
        $rewritten = $disenchanter->rewrite($code);
        self::assertStringContainsString('self::STATE_ENABLED', $rewritten);
        self::assertStringContainsString("return 'ignored';", $rewritten);
        self::assertStringNotContainsString('STATE_EXCLUDED', $rewritten);
    }

    /** @dataProvider promotionOptions */
    public function testPromotionOptionsHaveDefaultFactoryParity(bool $flags, bool $enums): void
    {
        $code = <<<'PHP'
            <?php
            final class Widget
            {
                public function permissions(): int
                {
                    $mode = 2 | 4 | 8;
                    return $mode;
                }
            }
            PHP;
        $default = DisenchanterFactory::create(flagSets: $flags, backedEnums: $enums)->build();
        $scoped = DisenchanterFactory::createWithScope(
            DisenchantScope::default(),
            flagSets: $flags,
            backedEnums: $enums,
        )->build();

        self::assertEquals($default->detect($code, 'src/Widget.php'), $scoped->detect($code, 'src/Widget.php'));
        self::assertSame($code, $default->rewrite($code, 1, 'tests/Widget.php'));
        self::assertSame($code, $scoped->rewrite($code, 1, 'tests/Widget.php'));

        if ($flags) {
            $rewritten = $default->rewrite($code, 1, 'src/Widget.php');
            self::assertStringContainsString('self::Mode2 | self::Mode4 | self::Mode8', $rewritten);
            self::assertSame($rewritten, $scoped->rewrite($code, 1, 'src/Widget.php'));
            self::assertSame($rewritten, $default->rewrite($rewritten, 1, 'src/Widget.php'));

            return;
        }

        if ($enums) {
            $rewritten = $default->rewrite($code, 1, 'src/Widget.php');
            self::assertStringContainsString('Mode::V2->value | Mode::V4->value | Mode::V8->value', $rewritten);
            self::assertSame($rewritten, $scoped->rewrite($code, 1, 'src/Widget.php'));
            self::assertSame($rewritten, $scoped->rewrite($rewritten, 1, 'src/Widget.php'));

            return;
        }

        foreach ([$default, $scoped] as $disenchanter) {
            try {
                $disenchanter->rewrite($code, 1, 'src/Widget.php');
                self::fail('A heterogeneous group must not fall back to one class constant.');
            } catch (MixedConstantGroupException) {
                self::assertTrue(true);
            }
        }
    }

    public static function promotionOptions(): array
    {
        return [[true, true], [true, false], [false, true], [false, false]];
    }
}
