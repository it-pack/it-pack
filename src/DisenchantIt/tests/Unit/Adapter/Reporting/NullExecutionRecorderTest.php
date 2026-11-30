<?php

declare(strict_types=1);

namespace ItPack\DisenchantIt\Tests\Unit\Adapter\Reporting;

use Codeception\Test\Unit;
use ItPack\DisenchantIt\Adapter\Reporting\NullExecutionRecorder;
use ItPack\DisenchantIt\Contract\Reporting\ExecutionRecorderInterface;
use ItPack\DisenchantIt\ValueObject\Execution\DisenchantOccurrence;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(NullExecutionRecorder::class)]
final class NullExecutionRecorderTest extends Unit
{
    public function testRecordIsNoop(): void
    {
        $recorder = new NullExecutionRecorder();

        $this->assertInstanceOf(ExecutionRecorderInterface::class, $recorder);
        $recorder->record(new DisenchantOccurrence('disenchant.it.test.v1'));
    }
}
