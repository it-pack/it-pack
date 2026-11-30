<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Adapter\Naming;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\Naming\ConstantNameResolver;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralKind;
use ItPack\DisenchantIt\ValueObject\Literal\LiteralRole;
use ItPack\DisenchantIt\ValueObject\Literal\NumberLiteral;
use ItPack\DisenchantIt\ValueObject\Literal\StringLiteral;
use ItPack\DisenchantIt\ValueObject\Naming\NamePolicy;
use ItPack\DisenchantIt\ValueObject\Source\NamingContext;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ConstantNameResolver::class)]
final class ConstantNameResolverTest extends Unit
{
    public function testResolveStringLiteral(): void
    {
        $resolver = ConstantNameResolver::create();

        $lit = new StringLiteral(
            value: 'admin-user',
            line: 1,
            role: LiteralRole::Unclassified,
            className: 'C',
            methodName: 'm',
            kind: LiteralKind::String->value,
        );

        $this->assertSame('ADMIN_USER', $resolver->resolve($lit));
    }

    public function testResolveNumberLiteralWithContext(): void
    {
        $resolver = ConstantNameResolver::create();

        $lit = new NumberLiteral(
            kind: LiteralKind::Int->value,
            value: '30',
            raw: '30',
            line: 1,
            role: LiteralRole::NumericExpression,
            className: 'C',
            methodName: 'm',
            namingContext: new NamingContext(variableName: 'timeoutMs'),
        );

        $this->assertSame('TIMEOUT_MS', $resolver->resolve($lit));
    }

    public function testPolicyIsApplied(): void
    {
        $resolver = ConstantNameResolver::create(
            policy: new NamePolicy(prefix: 'PREFIX_'),
        );

        $lit = new StringLiteral(
            value: 'foo',
            line: 1,
            role: LiteralRole::Unclassified,
            className: 'C',
            methodName: 'm',
            kind: LiteralKind::String->value,
        );

        $this->assertSame('PREFIX_FOO', $resolver->resolve($lit));
    }

    public function testCreateReturnsInstance(): void
    {
        $resolver = ConstantNameResolver::create();

        $this->assertInstanceOf(ConstantNameResolver::class, $resolver);
    }
}
