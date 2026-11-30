<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit;

use Codeception\Test\Unit;
use InvalidArgumentException;
use ItPack\DisenchantIt\Contract\DisenchanterInterface;
use ItPack\DisenchantIt\Factory\DetectorFactory;
use ItPack\DisenchantIt\Factory\DisenchanterFactory;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScope;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(DisenchantScope::class)]
final class DisenchanterScopeTest extends Unit
{
    private DisenchanterInterface $disenchanter;

    protected function setUp(): void
    {
        // The composition root's default scope opts out of test/fixture/var
        // directories.
        $this->disenchanter = DisenchanterFactory::create()->build();
    }

    private const string CODE = <<<'PHP'
        <?php
        class C {
            public function a(): string { return 'admin-user'; }
            public function b(): string { return 'admin-user'; }
        }
        PHP;

    public function testDetectAnalysesANonIgnoredPath(): void
    {
        $candidates = $this->disenchanter->detect(self::CODE, 'src/C.php');

        $this->assertArrayHasKey('admin-user', $candidates);
    }

    public function testDetectSkipsAnIgnoredTestPath(): void
    {
        $this->assertSame([], $this->disenchanter->detect(self::CODE, 'tests/C.php'));
    }

    public function testRewriteLeavesAnIgnoredTestFileUnchanged(): void
    {
        $rewritten = $this->disenchanter->rewrite(self::CODE, 1, 'tests/C.php');

        $this->assertSame(self::CODE, $rewritten, 'ignored test file must not be rewritten');
    }

    public function testDefaultAndExplicitDefaultHaveParity(): void
    {
        $explicit = DisenchanterFactory::createWithScope(DisenchantScope::default())->build();
        foreach (['src/C.php', 'tests/C.php', 'fixtures/C.php', 'var/C.php'] as $path) {
            $this->assertEquals($this->disenchanter->detect(self::CODE, $path), $explicit->detect(self::CODE, $path));
            $rewritten = $this->disenchanter->rewrite(self::CODE, 1, $path);
            $this->assertSame($rewritten, $explicit->rewrite(self::CODE, 1, $path));
        }
    }

    public function testExplicitScopeAllowsConventionalPathsAndAppliesFilters(): void
    {
        $scoped = DisenchanterFactory::createWithScope(new DisenchantScope(
            includePaths: ['tests/**', 'fixtures/**', 'var/**'],
            excludePaths: ['var/excluded/**'],
            excludeLiteralValues: ['blocked-value'],
        ))->build();
        $code = str_replace("'admin-user'", "'blocked-value'", self::CODE);

        foreach (['tests/C.php', 'fixtures/C.php', 'var/C.php'] as $path) {
            $this->assertArrayHasKey('admin-user', $scoped->detect(self::CODE, $path));
            $this->assertNotSame(self::CODE, $scoped->rewrite(self::CODE, 1, $path));
            $this->assertSame([], $scoped->detect($code, $path));
        }
        $this->assertSame([], $scoped->detect(self::CODE, 'src/C.php'));
        $this->assertSame([], $scoped->detect(self::CODE, 'var/excluded/C.php'));
        $this->assertSame([], $scoped->detect(self::CODE));
    }

    public function testScopeControlsHeredocCollection(): void
    {
        $code = <<<'PHP'
            <?php
            class C { public function a(): string { return <<<'SQL'
            SELECT * FROM users
            SQL; } }
            PHP;
        $short = DisenchanterFactory::createWithScope(new DisenchantScope(maxHeredocBodyChars: 5))->build();
        $long = DisenchanterFactory::createWithScope(new DisenchantScope(maxHeredocBodyChars: 100))->build();
        $this->assertSame([], $short->detect($code, 'tests/C.php'));
        $this->assertNotEmpty($long->detect($code, 'tests/C.php'));
    }

    public function testZeroHeredocLimitMeansUnlimited(): void
    {
        $code = <<<'PHP'
            <?php
            class C { public function a(): string { return <<<'SQL'
            SELECT * FROM users
            SQL; } }
            PHP;
        $unlimited = DisenchanterFactory::createWithScope(new DisenchantScope(maxHeredocBodyChars: 0))->build();
        $this->assertNotEmpty($unlimited->detect($code, 'tests/C.php'));
    }

    public function testScopeFqcnFlagControlsFilteringAndPromotion(): void
    {
        $code = <<<'PHP'
            <?php
            class C { public function a(): string { return 'App\\Example'; } }
            PHP;
        $disabled = DisenchanterFactory::createWithScope(new DisenchantScope())->build();
        $enabled = DisenchanterFactory::createWithScope(new DisenchantScope(convertFqcnToClassConst: true))->build();
        $legacy = DisenchanterFactory::create(convertFqcnToClassConst: true)->build();
        $this->assertSame([], $disabled->detect($code, 'src/C.php'));
        $this->assertNotEmpty($enabled->detect($code, 'src/C.php'));
        $this->assertStringContainsString('::class', $enabled->rewrite($code, 1, 'src/C.php'));
        $this->assertSame($legacy->rewrite($code, 1, 'src/C.php'), $enabled->rewrite($code, 1, 'src/C.php'));
    }

    public function testNamespaceScopeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DetectorFactory::createWithScope(new DisenchantScope(includeNamespaces: ['App']));
    }

    public function testExcludedNamespaceScopeIsRejectedByTopLevelFactory(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DisenchanterFactory::createWithScope(new DisenchantScope(excludeNamespaces: ['App']));
    }
}
