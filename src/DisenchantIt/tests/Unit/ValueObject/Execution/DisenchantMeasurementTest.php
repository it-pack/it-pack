<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\ValueObject\Execution;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\ValueObject\Execution\DisenchantMeasurement;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(DisenchantMeasurement::class)]
final class DisenchantMeasurementTest extends Unit
{
    public function testKindAndNormalize(): void
    {
        $m = new DisenchantMeasurement(name: 'detected.count', value: 42, unit: 'literals');

        $this->assertSame('disenchant.it.measurement.v1', $m->kind());
        $this->assertSame([
            'kind' => 'disenchant.it.measurement.v1',
            'name' => 'detected.count',
            'value' => 42,
            'unit' => 'literals',
        ], $m->normalize());
    }

    public function testDefaultUnitIsEmptyString(): void
    {
        $m = new DisenchantMeasurement(name: 'x', value: 1);

        $this->assertSame('', $m->unit);
    }
}
