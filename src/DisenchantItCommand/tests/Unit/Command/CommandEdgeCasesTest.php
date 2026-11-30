<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\ApplicationStatus;
use ItPack\DisenchantItCommand\Command\CommandName;
use ItPack\DisenchantItCommand\Command\Diagnostic;
use ItPack\DisenchantItCommand\Command\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Request;
use ItPack\DisenchantItCommand\Command\Result;
use ItPack\DisenchantItCommand\Command\Status;
use ItPack\DisenchantItCommand\Command\VerificationStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Request::class)]
#[CoversClass(Result::class)]
final class CommandEdgeCasesTest extends TestCase
{
    public function testRequestPathsNotListOfStringsThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Request(CommandName::Detect, paths: ['src', 123]);
    }

    public function testRequestExcludesNotListOfStringsThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Request(CommandName::Detect, excludes: ['src', 123]);
    }

    public function testResultInvalidOutputFormatThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Result(CommandName::Detect, Status::Success, true, outputFormat: 'xml');
    }

    /** @noinspection PhpParamsInspection */
    public function testResultInvalidDiagnosticsThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Result(
            CommandName::Detect,
            Status::Failed,
            false,
            diagnostics: ['not-a-diagnostic'],
        );
    }

    /** @noinspection PhpParamsInspection */
    public function testResultInvalidFindingsThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Result(
            CommandName::Detect,
            Status::Failed,
            false,
            findings: ['not-a-finding'],
        );
    }

    /** @noinspection PhpParamsInspection */
    public function testResultInvalidChangesThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Result(
            CommandName::Detect,
            Status::Failed,
            false,
            changes: ['not-a-change'],
        );
    }

    public function testResultCountsMoreThan32ThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $counts = [];
        for ($i = 0; $i < 33; ++$i) {
            $counts['key' . $i] = $i;
        }
        new Result(CommandName::Detect, Status::Success, true, counts: $counts);
    }

    public function testResultCountKeyNotStringThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Result(CommandName::Detect, Status::Success, true, counts: [0 => 1]);
    }

    public function resultNegativeCountThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Result(CommandName::Detect, Status::Success, true, counts: ['files' => -1]);
    }

    public function testResultSuccessWithIncompleteThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Result(CommandName::Detect, Status::Success, false);
    }

    public function testResultSuccessWithDiagnosticsThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Result(
            CommandName::Detect,
            Status::Success,
            true,
            diagnostics: [new Diagnostic(DiagnosticCode::Internal)],
        );
    }

    public function testResultSuccessWithFailedVerificationThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Result(
            CommandName::Detect,
            Status::Success,
            true,
            verification: VerificationStatus::Failed,
        );
    }

    public function testResultSuccessWithPartialApplicationThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Result(
            CommandName::Detect,
            Status::Success,
            true,
            application: ApplicationStatus::Partial,
        );
    }

    public function testResultSuccessWithUncertainApplicationThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Result(
            CommandName::Detect,
            Status::Success,
            true,
            application: ApplicationStatus::Uncertain,
        );
    }
}
