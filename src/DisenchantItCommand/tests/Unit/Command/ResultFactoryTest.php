<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Codeception\Test\Unit;
use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\Report\ApplicationStatus;
use ItPack\DisenchantItCommand\Command\Report\AppliedPathsInterface;
use ItPack\DisenchantItCommand\Command\Report\ChangeInterface;
use ItPack\DisenchantItCommand\Command\Report\ConfigurationExplanationInterface;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\FindingInterface;
use ItPack\DisenchantItCommand\Command\Report\Result;
use ItPack\DisenchantItCommand\Command\Report\ResultFactory;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Report\VerificationStatus;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ResultFactory::class)]
class ResultFactoryTest extends Unit
{
    public function testRejectsInvalidFormatAtConstruction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ResultFactory('invalid');
    }

    public function testRejectsInvalidDiagnosticLimitAtConstruction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ResultFactory(OutputFormat::TEXT, 1000000, 0);
    }

    public function testDiagnosticsBeyondConfiguredLimitAreMarkedIncompleteNotTruncated(): void
    {
        $factory = new ResultFactory(OutputFormat::JSON, 1000000, 1);

        $result = $factory->withDiagnosticCodes(
            CommandName::Detect,
            Status::Failed,
            false,
            diagnostics: [DiagnosticCode::ParseFailed, DiagnosticCode::InputLimit],
        );

        self::assertFalse($result->complete);
        self::assertSame(Status::Failed, $result->status);
        self::assertCount(1, $result->diagnostics);
        self::assertSame(DiagnosticCode::ReportLimit, $result->diagnostics[0]->code);
    }

    public function testDiagnosticsWithinConfiguredLimitArePreserved(): void
    {
        $factory = new ResultFactory(OutputFormat::JSON, 1000000, 2);

        $result = $factory->withDiagnosticCodes(
            CommandName::Detect,
            Status::Failed,
            false,
            diagnostics: [DiagnosticCode::ParseFailed, DiagnosticCode::InputLimit],
        );

        self::assertCount(2, $result->diagnostics);
        self::assertSame(DiagnosticCode::ParseFailed, $result->diagnostics[0]->code);
        self::assertSame(DiagnosticCode::InputLimit, $result->diagnostics[1]->code);
    }

    public function testDiagnosticOverflowPreservesPartialApplicationState(): void
    {
        $factory = new ResultFactory(OutputFormat::JSON, 1000000, 1);
        $changes = [
            new class () implements ChangeInterface {
                public function jsonSerialize(): mixed
                {
                    return [];
                }
            },
        ];

        $result = $factory->withDiagnosticCodes(
            CommandName::Fix,
            Status::Failed,
            false,
            counts: ['files' => 2, 'changes' => 2, 'applied' => 1],
            diagnostics: [DiagnosticCode::ApplyFailed, DiagnosticCode::ApplyRenameFailed],
            verification: VerificationStatus::Passed,
            application: ApplicationStatus::Partial,
            changes: $changes,
            appliedPaths: ['a.php'],
        );

        self::assertFalse($result->complete);
        self::assertSame(Status::Failed, $result->status);
        self::assertCount(1, $result->diagnostics);
        self::assertSame(DiagnosticCode::ReportLimit, $result->diagnostics[0]->code);
        self::assertSame(ApplicationStatus::Partial, $result->application);
        self::assertSame(VerificationStatus::Passed, $result->verification);
        self::assertSame(['files' => 2, 'changes' => 2, 'applied' => 1], $result->counts);
        self::assertSame($changes, $result->changes);
        self::assertInstanceOf(AppliedPathsInterface::class, $result);
        self::assertSame(['a.php'], $result->appliedPaths);
    }

    public function testBuild(): void
    {
        $outputFormat = OutputFormat::JSON;
        $factory = new ResultFactory($outputFormat);

        $command = CommandName::Init;
        $status  = Status::Success;
        $counts = ['foo' => 1];
        $diagnostics = [];
        $verification = VerificationStatus::Passed;
        $application = ApplicationStatus::Complete;
        $findings = [
            new class () implements FindingInterface {
                public null|string $path {
                    get {
                        return '/';
                    }
                }

                public int|null $line {
                    get {
                        return 1;
                    }
                }

                public null|string $role {
                    get {
                        return 'foo';
                    }
                }

                public function jsonSerialize(): mixed
                {
                    return [];
                }
            },
        ];
        $changes = [
            new class () implements ChangeInterface {
                public function jsonSerialize(): mixed
                {
                    return [];
                }
            },
        ];
        $configuration = new class () implements ConfigurationExplanationInterface {
            /** @return array<string, array{value: mixed, origin: 'default'|'file'|'environment'|'cli'}> */
            public function jsonSerialize(): array
            {
                return [];
            }
        };

        $result = $factory->build(
            $command,
            $status,
            true,
            $counts,
            $diagnostics,
            $verification,
            $application,
            $findings,
            $changes,
            $configuration,
        );

        self::assertInstanceOf(Result::class, $result);

        self::assertSame($command, $result->command);
        self::assertSame($status, $result->status);
        self::assertTrue($result->complete);
        self::assertSame($counts, $result->counts);
        self::assertSame($diagnostics, $result->diagnostics);
        self::assertSame($verification, $result->verification);
        self::assertSame($application, $result->application);
        self::assertSame($findings, $result->findings);
        self::assertSame($changes, $result->changes);
        self::assertSame($configuration, $result->configuration);
        self::assertSame($outputFormat, $result->outputFormat);
    }

    public function testWithDiagnosticCodes(): void
    {
        $outputFormat = OutputFormat::JSON;
        $factory = new ResultFactory($outputFormat);

        $command = CommandName::Init;
        $status  = Status::Failed;
        $counts = ['foo' => 1];
        $diagnostics = [DiagnosticCode::ConfigRead];
        $verification = VerificationStatus::Failed;
        $application = ApplicationStatus::Uncertain;
        $findings = [
            new class () implements FindingInterface {
                public null|string $path {
                    get {
                        return '/';
                    }
                }

                public int|null $line {
                    get {
                        return 1;
                    }
                }

                public null|string $role {
                    get {
                        return 'foo';
                    }
                }

                public function jsonSerialize(): mixed
                {
                    return [];
                }
            },
        ];
        $changes = [
            new class () implements ChangeInterface {
                public function jsonSerialize(): mixed
                {
                    return [];
                }
            },
        ];
        $configuration = new class () implements ConfigurationExplanationInterface {
            /** @return array<string, array{value: mixed, origin: 'default'|'file'|'environment'|'cli'}> */
            public function jsonSerialize(): array
            {
                return [];
            }
        };

        $result = $factory->withDiagnosticCodes(
            $command,
            $status,
            false,
            $counts,
            $diagnostics,
            $verification,
            $application,
            $findings,
            $changes,
            $configuration,
        );

        self::assertInstanceOf(Result::class, $result);

        self::assertSame($command, $result->command);
        self::assertSame($status, $result->status);
        self::assertFalse($result->complete);
        self::assertSame($counts, $result->counts);
        self::assertSame($diagnostics[0], $result->diagnostics[0]->code);
        self::assertSame($verification, $result->verification);
        self::assertSame($application, $result->application);
        self::assertSame($findings, $result->findings);
        self::assertSame($changes, $result->changes);
        self::assertSame($configuration, $result->configuration);
        self::assertSame($outputFormat, $result->outputFormat);
    }
}
