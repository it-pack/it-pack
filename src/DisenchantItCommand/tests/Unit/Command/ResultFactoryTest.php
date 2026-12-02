<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Codeception\Test\Unit;
use ItPack\DisenchantItCommand\Command\ApplicationStatus;
use ItPack\DisenchantItCommand\Command\ChangeInterface;
use ItPack\DisenchantItCommand\Command\CommandName;
use ItPack\DisenchantItCommand\Command\ConfigurationExplanationInterface;
use ItPack\DisenchantItCommand\Command\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\FindingInterface;
use ItPack\DisenchantItCommand\Command\OutputFormat;
use ItPack\DisenchantItCommand\Command\Result;
use ItPack\DisenchantItCommand\Command\ResultFactory;
use ItPack\DisenchantItCommand\Command\Status;
use ItPack\DisenchantItCommand\Command\VerificationStatus;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ResultFactory::class)]
class ResultFactoryTest extends Unit
{
    public function testBuild(): void
    {
        $factory = new ResultFactory();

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
            /** @return array<string, array{value: bool|int|string|null, origin: string}> */
            public function jsonSerialize(): array
            {
                return [];
            }
        };
        $outputFormat = OutputFormat::DEFAULT;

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
            $outputFormat,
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
        $factory = new ResultFactory();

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
            /** @return array<string, array{value: bool|int|string|null, origin: string}> */
            public function jsonSerialize(): array
            {
                return [];
            }
        };
        $outputFormat = OutputFormat::DEFAULT;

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
            $outputFormat,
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
