<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Factory;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\Naming\DictionaryNameResolver;
use ItPack\DisenchantIt\Contract\DisenchanterInterface;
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
}
