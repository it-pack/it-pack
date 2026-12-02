<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Closure;
use Codeception\Attribute\DataProvider;
use InvalidArgumentException;
use ItPack\CommandIt\Bootstrap\CommandItFactory;
use ItPack\CommandIt\SDK\CommandBuilder;
use ItPack\CommandIt\SDK\CommandDefinitionBuilder;
use ItPack\DisenchantItCommand\Command\Dispatch\Handler;
use ItPack\DisenchantItCommand\Command\Dispatch\Registration;
use ItPack\DisenchantItCommand\Command\Report\Change;
use ItPack\DisenchantItCommand\Command\Report\Diagnostic;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\Finding;
use ItPack\DisenchantItCommand\Command\Report\Result;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\Request;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use ItPack\DisenchantItCommand\Command\UseCase\UseCaseInterface;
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
            static function (RequestInterface $request) use (&$called): Result {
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
            static fn (RequestInterface $request): Result => new Result($request->command, Status::Success, true),
        );
        self::assertSame('detect', $handler->handles());
    }

    #[DataProvider('useCaseVariants')]
    public function testHandlerAcceptsCustomRequests(bool $useObject): void
    {
        $request = self::customRequest(CommandName::Detect);
        $useCase = $useObject
            ? new class () implements UseCaseInterface {
                public function __invoke(RequestInterface $request): ResultInterface
                {
                    return new Result($request->command, Status::Success, true);
                }
            }
        : static fn (RequestInterface $input): ResultInterface => new Result($input->command, Status::Success, true);
        $handler = new Handler(CommandName::Detect, $useCase);
        $definition = new CommandDefinitionBuilder()->name('detect')->build();

        $result = $handler->handle(new CommandBuilder()->definition($definition)->payload($request)->build());

        $payload = $result->payload();
        self::assertInstanceOf(ResultInterface::class, $payload);
        self::assertSame(Status::Success, $payload->status);
    }

    /** @return array<string, array{bool}> */
    public static function useCaseVariants(): array
    {
        return ['closure' => [false], 'use case' => [true]];
    }

    public function testHandlerRejectsMismatchedCustomRequest(): void
    {
        $handler = new Handler(
            CommandName::Detect,
            static fn (RequestInterface $request): ResultInterface =>
                new Result($request->command, Status::Success, true),
        );
        $definition = new CommandDefinitionBuilder()->name('detect')->build();
        $command = new CommandBuilder()->definition($definition)
            ->payload(self::customRequest(CommandName::Check))->build();

        $this->expectException(InvalidArgumentException::class);
        $handler->handle($command);
    }

    private static function customRequest(CommandName $command): RequestInterface
    {
        return new class ($command) implements RequestInterface {
            public ?array $paths = null;
            public ?string $config = null;
            public ?bool $dryRun = null;
            public ?array $excludes = null;
            public ?string $format = null;

            public function __construct(public CommandName $command)
            {
            }
        };
    }

    public function testHandlerRejectsMismatchedCommand(): void
    {
        $handler = new Handler(
            CommandName::Detect,
            static fn (RequestInterface $request): Result => new Result($request->command, Status::Success, true),
        );
        $bus = CommandItFactory::create();
        $registration = new Registration(
            new CommandDefinitionBuilder(),
            static fn (CommandName $name, Closure|UseCaseInterface $useCase): Handler => new Handler($name, $useCase),
        );
        $registration->register(
            $bus->registry(),
            CommandName::Check,
            static fn (RequestInterface $request): Result => new Result($request->command, Status::Success, true),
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
            static fn (RequestInterface $request): Result => new Result(CommandName::Check, Status::Success, true),
        );
        $bus = CommandItFactory::create();
        $registration = new Registration(
            new CommandDefinitionBuilder(),
            static fn (CommandName $name, Closure|UseCaseInterface $useCase): Handler => new Handler($name, $useCase),
        );
        $registration->register(
            $bus->registry(),
            CommandName::Detect,
            static fn (RequestInterface $request): Result => new Result($request->command, Status::Success, true),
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
