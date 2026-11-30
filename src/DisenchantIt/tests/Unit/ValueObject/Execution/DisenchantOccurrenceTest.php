<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\ValueObject\Execution;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\ValueObject\Execution\DisenchantOccurrence;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(DisenchantOccurrence::class)]
final class DisenchantOccurrenceTest extends Unit
{
    public function testKindIsNameAndNormalize(): void
    {
        $occ = new DisenchantOccurrence(
            name: 'disenchant.it.magic_value.detected.v1',
            payload: ['count' => 3],
        );

        $this->assertSame('disenchant.it.magic_value.detected.v1', $occ->kind());
        $this->assertSame([
            'kind' => 'disenchant.it.magic_value.detected.v1',
            'payload' => ['count' => 3],
        ], $occ->normalize());
    }

    public function testDefaultPayloadIsEmptyArray(): void
    {
        $occ = new DisenchantOccurrence(name: 'disenchant.it.rewrite.v1');

        $this->assertSame([], $occ->payload);
    }
}
