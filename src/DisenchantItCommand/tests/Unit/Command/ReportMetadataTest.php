<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\Report\Change;
use ItPack\DisenchantItCommand\Command\Report\Diagnostic;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\Finding;
use ItPack\DisenchantItCommand\Command\Report\Result;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Change::class)]
#[CoversClass(Finding::class)]
#[CoversClass(Result::class)]
final class ReportMetadataTest extends TestCase
{
    public function testSuccessfulResultRejectsFailureDiagnostic(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Result(
            CommandName::Check,
            Status::Success,
            true,
            diagnostics: [new Diagnostic(DiagnosticCode::ParseFailed)],
        );
    }

    public function testFailureRetainsDiagnostic(): void
    {
        $diagnostic = new Diagnostic(DiagnosticCode::ParseFailed);
        $result = new Result(CommandName::Check, Status::Failed, false, diagnostics: [$diagnostic]);
        self::assertSame([$diagnostic], $result->diagnostics);
    }

    public function testValidRelativeMetadataIsPreserved(): void
    {
        $finding = new Finding("src/caf\u{00e9}.php", 2, 'array_key');
        $change = new Change('src/Example.php', 'source');
        $result = new Result(
            CommandName::Detect,
            Status::Success,
            true,
            counts: ['files_scanned' => 1],
            findings: [$finding],
            changes: [$change],
        );
        self::assertSame([$finding], $result->findings);
        self::assertSame([$change], $result->changes);
    }

    public function testFindingRejectsParentTraversal(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Finding('src/../../secret');
    }

    public function testFindingAcceptsFirstLineAndAbsentLine(): void
    {
        self::assertSame(1, new Finding(line: 1)->line);
        self::assertNull(new Finding()->line);
    }

    public function testFindingRejectsLineZero(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Finding(line: 0);
    }

    public function testChangeRejectsParentTraversal(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Change('../secret', 'source');
    }

    public function testFindingRejectsAbsolutePath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Finding('/etc/passwd');
    }

    public function testChangeRejectsWindowsPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Change('C:\\secret', 'source');
    }

    public function testFindingRejectsBackslashRoot(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Finding('\\secret');
    }

    public function testFindingRejectsInvalidUtf8(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Finding("src/\xff.php");
    }

    public function testFindingRejectsControlCharacters(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Finding("src/\x1b[31mfile.php");
    }

    public function testChangeRejectsUnnormalizedPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Change('src//file.php', 'source');
    }

    public function testFindingRejectsOverlongPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Finding(str_repeat('a', 4097));
    }

    public function testFindingRejectsUnsafeRole(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Finding(role: "role\nsecret");
    }

    public function testChangeRejectsOverlongKind(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Change('src/file.php', str_repeat('a', 65));
    }

    public function testCountsRejectUnsafeKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Result(CommandName::Detect, Status::Success, true, counts: ["bad\nkey" => 1]);
    }

    public function testCountsRejectNegativeValues(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Result(CommandName::Detect, Status::Success, true, counts: ['files' => -1]);
    }

    public function testCountsRejectOverlongKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Result(CommandName::Detect, Status::Success, true, counts: [str_repeat('a', 65) => 1]);
    }

    public function testCountsRejectExcessCardinality(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Result(
            CommandName::Detect,
            Status::Success,
            true,
            counts: array_fill_keys(
                array_map(static fn (int $i): string => 'count' . $i, range(1, 33)),
                0,
            ),
        );
    }

    public function testExactMetadataLimitsAreAccepted(): void
    {
        $path = str_repeat('a', 4096);
        $key = str_repeat('a', 64);
        $counts = array_fill_keys(array_map(static fn (int $i): string => 'count' . $i, range(1, 31)), 0);
        $counts[$key] = 1;
        $result = new Result(
            CommandName::Detect,
            Status::Success,
            true,
            counts: $counts,
            findings: [new Finding($path, role: $key)],
        );
        self::assertCount(32, $result->counts);
        self::assertSame($path, $result->findings[0]->path);
    }
}
