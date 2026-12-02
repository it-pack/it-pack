<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Closure;
use InvalidArgumentException;
use ItPack\CommandIt\Bootstrap\CommandItFactory;
use ItPack\CommandIt\SDK\CommandBuilder;
use ItPack\CommandIt\SDK\CommandDefinitionBuilder;
use ItPack\DisenchantItCommand\Command\Dispatch\Handler;
use ItPack\DisenchantItCommand\Command\Dispatch\Registration;
use ItPack\DisenchantItCommand\Command\Report\ApplicationStatus;
use ItPack\DisenchantItCommand\Command\Report\Change;
use ItPack\DisenchantItCommand\Command\Report\Diagnostic;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\Finding;
use ItPack\DisenchantItCommand\Command\Report\Result;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\Request;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use ItPack\DisenchantItCommand\Command\UseCase\UseCaseInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Registration::class)]
#[CoversClass(Request::class)]
#[CoversClass(Result::class)]
#[CoversClass(ApplicationStatus::class)]
#[CoversClass(CommandName::class)]
#[CoversClass(Diagnostic::class)]
#[CoversClass(DiagnosticCode::class)]
#[CoversClass(Change::class)]
#[CoversClass(Finding::class)]
#[CoversClass(Status::class)]
#[CoversClass(UseCaseInterface::class)]
#[CoversClass(Handler::class)]
final class CommandContractsTest extends TestCase
{
    public function testDetectDispatches(): void
    {
        $this->assertDispatch(CommandName::Detect);
    }

    public function testCheckDispatches(): void
    {
        $this->assertDispatch(CommandName::Check);
    }

    public function testFixDispatches(): void
    {
        $this->assertDispatch(CommandName::Fix);
    }

    public function testConfigValidateDispatches(): void
    {
        $this->assertDispatch(CommandName::ConfigValidate);
    }

    public function testConfigExplainDispatches(): void
    {
        $this->assertDispatch(CommandName::ConfigExplain);
    }

    private function assertDispatch(CommandName $name): void
    {
        $bus = CommandItFactory::create();
        $request = new Request($name);
        $expected = new Result($name, Status::Success, true);
        $received = null;
        $factoryCalls = 0;
        $registration = new Registration(
            new CommandDefinitionBuilder(),
            static function (
                CommandName $actual,
                Closure|UseCaseInterface $useCase,
            ) use ($name, &$factoryCalls): Handler {
                self::assertSame($name, $actual);
                ++$factoryCalls;
                return new Handler($actual, $useCase);
            },
        );
        $registration->register(
            $bus->registry(),
            $name,
            static function (RequestInterface $input) use (&$received, $expected): Result {
                $received = $input;
                return $expected;
            },
        );
        self::assertSame(0, $factoryCalls);
        $command = new CommandBuilder()->definition($bus->registry()->definition($name->value))
            ->payload($request)->build();

        $result = $bus->dispatch($command);

        self::assertSame($request, $received);
        self::assertSame($expected, $result->payload());
        self::assertSame(1, $factoryCalls);
    }

    public function testExplicitEmptyAndFalseRemainDistinctFromAbsence(): void
    {
        $absent = new Request(CommandName::Fix);
        $explicit = new Request(CommandName::Fix, [], '', false);
        self::assertNull($absent->paths);
        self::assertSame([], $explicit->paths);
        self::assertSame('', $explicit->config);
        self::assertFalse($explicit->dryRun);
    }

    public function testRequestJsonIncludesAllFields(): void
    {
        $request = new Request(CommandName::Fix, ['src'], 'config.php', false, ['vendor']);

        self::assertSame(
            '{"command":"fix","paths":["src"],"config":"config.php","dryRun":false,'
                . '"excludes":["vendor"],"format":null,"directory":null}',
            json_encode($request, JSON_THROW_ON_ERROR),
        );
    }

    public function testIncompleteResultCannotBeSuccessful(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Result(CommandName::Check, Status::Success, false);
    }

    public function testPartialWriteCannotBeSuccessful(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Result(CommandName::Fix, Status::Success, true, application: ApplicationStatus::Partial);
    }

    public function testReportCapsAcceptExactLimits(): void
    {
        $result = new Result(
            CommandName::Detect,
            Status::Failed,
            false,
            diagnostics: array_fill(0, 1000, new Diagnostic(DiagnosticCode::ReportLimit)),
            findings: array_fill(0, 10000, new Finding()),
            changes: array_fill(0, 1000, new Change('src/file.php', 'rewrite')),
        );

        self::assertCount(1000, $result->diagnostics);
        self::assertCount(10000, $result->findings);
        self::assertCount(1000, $result->changes);
    }

    public function testDiagnosticCapFailsExplicitly(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Diagnostics must be a list of at most 1000 entries.');
        new Result(
            CommandName::Detect,
            Status::Failed,
            false,
            diagnostics: array_fill(0, 1001, new Diagnostic(DiagnosticCode::ReportLimit)),
        );
    }

    public function testFindingCapFailsExplicitly(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Findings must be a list of at most 10000 entries.');
        new Result(CommandName::Detect, Status::Failed, false, findings: array_fill(0, 10001, new Finding()));
    }

    public function testChangeCapFailsExplicitly(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Changes must be a list of at most 1000 entries.');
        new Result(
            CommandName::Detect,
            Status::Failed,
            false,
            changes: array_fill(0, 1001, new Change('src/file.php', 'rewrite')),
        );
    }

    public function testWrongRequestCannotReachUseCase(): void
    {
        $bus = CommandItFactory::create();
        new Registration(
            new CommandDefinitionBuilder(),
            static fn (CommandName $name, Closure|UseCaseInterface $useCase): Handler => new Handler($name, $useCase),
        )->register(
            $bus->registry(),
            CommandName::Detect,
            static fn (RequestInterface $request): Result => new Result($request->command, Status::Success, true),
        );
        $command = new CommandBuilder()->definition($bus->registry()->definition('detect'))
            ->payload(new Request(CommandName::Check))->build();
        $this->expectException(InvalidArgumentException::class);
        $bus->dispatch($command);
    }
}
