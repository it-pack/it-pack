<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\ValueObject\Source;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\ValueObject\Source\NamingContext;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(NamingContext::class)]
final class NamingContextTest extends Unit
{
    public function testHasHintReturnsFalseWhenAllNull(): void
    {
        $ctx = new NamingContext();

        $this->assertFalse($ctx->hasHint());
    }

    public function testHasHintReturnsTrueWithVariableName(): void
    {
        $ctx = new NamingContext(variableName: 'timeoutMs');

        $this->assertTrue($ctx->hasHint());
    }

    public function testSignatureReturnsPipeJoinedFields(): void
    {
        $ctx = new NamingContext(variableName: 'timeoutMs', comment: 'hint', unit: 'ms');

        $this->assertSame('ms|timeoutMs|hint', $ctx->signature());
    }

    public function testSignatureSkipsNullFields(): void
    {
        $ctx = new NamingContext(comment: 'hint');

        $this->assertSame('||hint', $ctx->signature());
    }
}
