<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Closure;
use InvalidArgumentException;
use ItPack\CommandIt\Bootstrap\CommandItFactory;
use ItPack\CommandIt\SDK\CommandBuilder;
use ItPack\CommandIt\SDK\CommandDefinitionBuilder;
use ItPack\DisenchantItCommand\Command\Change;
use ItPack\DisenchantItCommand\Command\CommandName;
use ItPack\DisenchantItCommand\Command\Diagnostic;
use ItPack\DisenchantItCommand\Command\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Finding;
use ItPack\DisenchantItCommand\Command\Handler;
use ItPack\DisenchantItCommand\Command\Registration;
use ItPack\DisenchantItCommand\Command\Request;
use ItPack\DisenchantItCommand\Command\Result;
use ItPack\DisenchantItCommand\Command\Status;
use ItPack\DisenchantItCommand\Command\UseCaseInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

#[CoversClass(Registration::class)]
#[CoversClass(Handler::class)]
final class CommandBusTest extends TestCase
{
    public function testRegistrationAndDispatch(): void
    {
        $bus = CommandItFactory::create();
        $called = false;
        $registration = new Registration(
            new CommandDefinitionBuilder(),
            static fn (
                CommandName $name,
                Closure|UseCaseInterface $useCase,
            ): Handler => new Handler($name, $useCase),
        );
        $registration->register(
            $bus->registry(),
            CommandName::Detect,
            static function (Request $request) use (&$called): Result {
                $called = true;
                return new Result($request->command, Status::Success, true);
            },
        );
        $definition = $bus->registry()->definition(CommandName::Detect->value);
        $command = new CommandBuilder()
            ->definition($definition)
            ->payload(new Request(CommandName::Detect))
            ->build();
        $result = $bus->dispatch($command);
        self::assertTrue($called);
        $payload = $result->payload();
        self::assertInstanceOf(Result::class, $payload);
        self::assertSame(Status::Success, $payload->status);
    }

    public function testHandlerHandlesReturnsCommandName(): void
    {
        $handler = new Handler(
            CommandName::Detect,
            static fn (Request $request): Result => new Result($request->command, Status::Success, true),
        );
        self::assertSame('detect', $handler->handles());
    }

    public function testHandlerRejectsMismatchedCommand(): void
    {
        $handler = new Handler(
            CommandName::Detect,
            static fn (Request $request): Result => new Result($request->command, Status::Success, true),
        );
        $bus = CommandItFactory::create();
        $registration = new Registration(
            new CommandDefinitionBuilder(),
            static fn (CommandName $name, Closure|UseCaseInterface $useCase): Handler => new Handler($name, $useCase),
        );
        $registration->register(
            $bus->registry(),
            CommandName::Check,
            static fn (Request $request): Result => new Result($request->command, Status::Success, true),
        );

        $definition = $bus->registry()->definition(CommandName::Check->value);
        $command = new CommandBuilder()->definition($definition)->payload(new Request(CommandName::Check))->build();
        $this->expectException(InvalidArgumentException::class);
        $handler->handle($command);
    }

    public function testHandlerRejectsWrongResultCommand(): void
    {
        $handler = new Handler(
            CommandName::Detect,
            static fn (Request $request): Result => new Result(CommandName::Check, Status::Success, true),
        );
        $bus = CommandItFactory::create();
        $registration = new Registration(
            new CommandDefinitionBuilder(),
            static fn (CommandName $name, Closure|UseCaseInterface $useCase): Handler => new Handler($name, $useCase),
        );
        $registration->register(
            $bus->registry(),
            CommandName::Detect,
            static fn (Request $request): Result => new Result($request->command, Status::Success, true),
        );

        $definition = $bus->registry()->definition(CommandName::Detect->value);
        $command = new CommandBuilder()->definition($definition)->payload(new Request(CommandName::Detect))->build();
        $this->expectException(UnexpectedValueException::class);
        $handler->handle($command);
    }

    public function testRequestRejectsPathsForConfigCommand(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Request(CommandName::ConfigValidate, paths: ['src']);
    }

    public function testRequestRejectsDryRunForDetect(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Request(CommandName::Detect, dryRun: true);
    }

    public function testRequestRejectsInvalidFormat(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Request(CommandName::Detect, format: 'invalid');
    }

    public function testResultRejectsInvalidFormat(): void
    {
        try {
            new Result(CommandName::Detect, Status::Success, true, outputFormat: 'invalid');
            self::fail('Should have thrown.');
        } catch (InvalidArgumentException) {
        }
    }

    public function testResultRejectsTooManyDiagnostics(): void
    {
        try {
            new Result(
                CommandName::Detect,
                Status::Failed,
                false,
                diagnostics: array_fill(0, 1001, new Diagnostic(DiagnosticCode::Internal)),
            );
            self::fail('Should have thrown.');
        } catch (InvalidArgumentException) {
        }
    }

    public function testResultRejectsTooManyFindings(): void
    {
        try {
            new Result(
                CommandName::Detect,
                Status::Failed,
                false,
                findings: array_fill(0, 10001, new Finding()),
            );
            self::fail('Should have thrown.');
        } catch (InvalidArgumentException) {
        }
    }

    public function testResultRejectsTooManyChanges(): void
    {
        try {
            new Result(
                CommandName::Detect,
                Status::Failed,
                false,
                changes: array_fill(0, 1001, new Change('src/file.php', 'rewrite')),
            );
            self::fail('Should have thrown.');
        } catch (InvalidArgumentException) {
        }
    }

    public function testResultSuccessRejectsIncomplete(): void
    {
        try {
            new Result(CommandName::Detect, Status::Success, false);
            self::fail('Should have thrown.');
        } catch (InvalidArgumentException) {
        }
    }
}
