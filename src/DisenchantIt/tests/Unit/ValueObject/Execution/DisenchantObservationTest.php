<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\ValueObject\Execution;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\ValueObject\Execution\DisenchantObservation;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(DisenchantObservation::class)]
final class DisenchantObservationTest extends Unit
{
    public function testKindAndNormalize(): void
    {
        $obs = new DisenchantObservation(
            level: 'info',
            message: 'Detected magic value',
            context: ['count' => 3],
        );

        $this->assertSame('disenchant.it.observation.v1', $obs->kind());
        $this->assertSame([
            'kind' => 'disenchant.it.observation.v1',
            'level' => 'info',
            'message' => 'Detected magic value',
            'context' => ['count' => 3],
        ], $obs->normalize());
    }

    public function testDefaultContextIsEmptyArray(): void
    {
        $obs = new DisenchantObservation(level: 'warning', message: 'msg');

        $this->assertSame([], $obs->context);
    }
}
