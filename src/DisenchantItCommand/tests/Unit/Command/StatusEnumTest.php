<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use ItPack\DisenchantItCommand\Command\Report\ApplicationStatus;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Report\VerificationStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ApplicationStatus::class)]
#[CoversClass(VerificationStatus::class)]
#[CoversClass(Status::class)]
final class StatusEnumTest extends TestCase
{
    public function testApplicationStatusValues(): void
    {
        self::assertSame('not_attempted', ApplicationStatus::NotAttempted->value);
        self::assertSame('complete', ApplicationStatus::Complete->value);
        self::assertSame('partial', ApplicationStatus::Partial->value);
        self::assertSame('uncertain', ApplicationStatus::Uncertain->value);
    }

    public function testVerificationStatusValues(): void
    {
        self::assertSame('not_attempted', VerificationStatus::NotAttempted->value);
        self::assertSame('failed', VerificationStatus::Failed->value);
    }

    public function testStatusValues(): void
    {
        self::assertSame('success', Status::Success->value);
        self::assertSame('failed', Status::Failed->value);
        self::assertSame('invalid', Status::Invalid->value);
        self::assertSame('interrupted', Status::Interrupted->value);
    }

    public function testEnumsAreCases(): void
    {
        self::assertCount(4, ApplicationStatus::cases());
        self::assertCount(3, VerificationStatus::cases());
        self::assertCount(4, Status::cases());
    }
}
