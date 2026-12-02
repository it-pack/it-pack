<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\Report\ApplicationStatus;
use ItPack\DisenchantItCommand\Command\Report\Diagnostic;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\Result;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Report\VerificationStatus;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

#[CoversClass(Request::class)]
#[CoversClass(Result::class)]
final class CommandEdgeCasesTest extends TestCase
{
    /**
     * @param ?array<int, mixed> $paths
     * @param ?array<int, mixed> $excludes
     */
    private function constructRequest(
        CommandName $command,
        ?array $paths = null,
        ?array $excludes = null,
    ): Request {
        $request = new ReflectionClass(Request::class)->newInstanceWithoutConstructor();
        $constructor = new ReflectionMethod(Request::class, '__construct');
        $constructor->invoke($request, $command, $paths, null, null, $excludes, null);
        return $request;
    }

    /**
     * @param array<int|string, int> $counts
     * @param array<int|string, mixed> $diagnostics
     * @param array<int|string, mixed> $findings
     * @param array<int|string, mixed> $changes
     */
    private function constructResult(
        CommandName $command,
        Status $status,
        bool $complete,
        array $counts = [],
        array $diagnostics = [],
        array $findings = [],
        array $changes = [],
    ): Result {
        $result = new ReflectionClass(Result::class)->newInstanceWithoutConstructor();
        $constructor = new ReflectionMethod(Result::class, '__construct');
        $constructor->invoke(
            $result,
            $command,
            $status,
            $complete,
            $counts,
            $diagnostics,
            VerificationStatus::NotAttempted,
            ApplicationStatus::NotAttempted,
            $findings,
            $changes,
            null,
            'json',
        );
        return $result;
    }

    public function testRequestPathsNotListOfStringsThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->constructRequest(CommandName::Detect, paths: ['src', 123]);
    }

    public function testRequestExcludesNotListOfStringsThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->constructRequest(CommandName::Detect, excludes: ['src', 123]);
    }

    public function testResultInvalidOutputFormatThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Result(CommandName::Detect, Status::Success, true, outputFormat: 'xml');
    }

    public function testResultInvalidDiagnosticsThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->constructResult(CommandName::Detect, Status::Failed, false, diagnostics: ['not-a-diagnostic']);
    }

    public function testResultInvalidFindingsThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->constructResult(CommandName::Detect, Status::Failed, false, findings: ['not-a-finding']);
    }

    public function testResultInvalidChangesThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->constructResult(CommandName::Detect, Status::Failed, false, changes: ['not-a-change']);
    }

    public function testResultCountsMoreThan32ThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $counts = [];
        for ($i = 0; $i < 33; ++$i) {
            $counts['key' . $i] = $i;
        }
        $this->constructResult(CommandName::Detect, Status::Success, true, counts: $counts);
    }

    public function testResultCountKeyNotStringThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->constructResult(CommandName::Detect, Status::Success, true, counts: [0 => 1]);
    }

    public function testResultNegativeCountThrowsInvalidArgumentException(): void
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
