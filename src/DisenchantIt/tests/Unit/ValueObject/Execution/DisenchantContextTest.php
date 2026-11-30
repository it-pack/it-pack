<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\ValueObject\Execution;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\ValueObject\Execution\DisenchantContext;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(DisenchantContext::class)]
final class DisenchantContextTest extends Unit
{
    public function testKindAndNormalize(): void
    {
        $ctx = new DisenchantContext(seed: 'abc', startedAt: 1000);

        $this->assertSame('disenchant.it.context.v1', $ctx->kind());
        $this->assertSame([
            'kind' => 'disenchant.it.context.v1',
            'seed' => 'abc',
            'startedAt' => 1000,
        ], $ctx->normalize());
    }

    public function testImmutableProperties(): void
    {
        $ctx = new DisenchantContext(seed: 'abc', startedAt: 1000);

        $this->assertSame('abc', $ctx->seed);
        $this->assertSame(1000, $ctx->startedAt);
    }
}
