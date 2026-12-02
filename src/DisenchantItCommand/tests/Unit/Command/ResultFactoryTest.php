<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Codeception\Test\Unit;
use ItPack\DisenchantItCommand\Command\Report\ApplicationStatus;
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
        $this->expectException(\InvalidArgumentException::class);
        new ResultFactory('invalid');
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
            /** @return array<string, array{value: bool|int|string|null, origin: string}> */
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
            /** @return array<string, array{value: bool|int|string|null, origin: string}> */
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
