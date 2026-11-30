<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\ValueObject\Execution;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\ValueObject\Execution\DisenchantSnapshot;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(DisenchantSnapshot::class)]
final class DisenchantSnapshotTest extends Unit
{
    public function testKindAndNormalize(): void
    {
        $snap = new DisenchantSnapshot(data: ['key' => 'value']);

        $this->assertSame('disenchant.it.snapshot.v1', $snap->kind());
        $this->assertSame([
            'kind' => 'disenchant.it.snapshot.v1',
            'data' => ['key' => 'value'],
        ], $snap->normalize());
    }

    public function testEmptyDataIsAllowed(): void
    {
        $snap = new DisenchantSnapshot(data: []);

        $this->assertSame([], $snap->data);
    }
}
