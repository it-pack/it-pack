<?php

declare(strict_types=1);

namespace Tests\Unit\Factory;

use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScope;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScopeInterface;
use ItPack\DisenchantItCommand\Factory\ScopeConfigurationFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ScopeConfigurationFactory::class)]
final class ScopeConfigurationFactoryTest extends TestCase
{
    public function testEmptyScopeUsesDefaults(): void
    {
        $scope = new ScopeConfigurationFactory()->create([], false);

        self::assertInstanceOf(DisenchantScope::class, $scope);
        self::assertSame([], $scope->getIncludePaths());
        self::assertSame([], $scope->getExcludePaths());
        self::assertSame([], $scope->getExcludeLiteralValues());
        self::assertFalse($scope->isIgnoreTests());
        self::assertSame(DisenchantScopeInterface::DEFAULT_MAX_HEREDOC_BODY_CHARS, $scope->getMaxHeredocBodyChars());
        self::assertFalse($scope->isConvertFqcnToClassConst());
    }

    public function testExplicitZeroHeredocLimitIsPreserved(): void
    {
        $scope = new ScopeConfigurationFactory()->create(['maxHeredocBodyChars' => 0], false);

        self::assertSame(0, $scope->getMaxHeredocBodyChars());
    }

    public function testValuesAreMappedAndFqcnFlagPropagates(): void
    {
        $scope = new ScopeConfigurationFactory()->create([
            'includePaths' => ['src'],
            'excludePaths' => ['vendor'],
            'excludeLiteralValues' => ['secret'],
            'ignoreTests' => true,
            'maxHeredocBodyChars' => 42,
        ], true);

        self::assertSame(['src'], $scope->getIncludePaths());
        self::assertSame(['vendor'], $scope->getExcludePaths());
        self::assertSame(['secret'], $scope->getExcludeLiteralValues());
        self::assertTrue($scope->isIgnoreTests());
        self::assertSame(42, $scope->getMaxHeredocBodyChars());
        self::assertTrue($scope->isConvertFqcnToClassConst());
    }
}
