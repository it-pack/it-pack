<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Closure;
use InvalidArgumentException;
use ItPack\CommandIt\Bootstrap\CommandItFactory;
use ItPack\CommandIt\SDK\CommandBuilder;
use ItPack\CommandIt\SDK\CommandDefinitionBuilder;
use ItPack\DisenchantItCommand\Command\ApplicationStatus;
use ItPack\DisenchantItCommand\Command\Change;
use ItPack\DisenchantItCommand\Command\CommandName;
use ItPack\DisenchantItCommand\Command\ConfigurationExplanation;
use ItPack\DisenchantItCommand\Command\Diagnostic;
use ItPack\DisenchantItCommand\Command\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Finding;
use ItPack\DisenchantItCommand\Command\Handler;
use ItPack\DisenchantItCommand\Command\OutputFormat;
use ItPack\DisenchantItCommand\Command\Registration;
use ItPack\DisenchantItCommand\Command\Request;
use ItPack\DisenchantItCommand\Command\Result;
use ItPack\DisenchantItCommand\Command\Status;
use ItPack\DisenchantItCommand\Command\UseCaseInterface;
use ItPack\DisenchantItCommand\Command\VerificationStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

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

#[CoversClass(CommandName::class)]
#[CoversClass(OutputFormat::class)]
#[CoversClass(DiagnosticCode::class)]
final class CommandNameAndFormatTest extends TestCase
{
    public function testCommandNameValues(): void
    {
        self::assertSame('detect', CommandName::Detect->value);
        self::assertSame('check', CommandName::Check->value);
        self::assertSame('fix', CommandName::Fix->value);
        self::assertSame('config:validate', CommandName::ConfigValidate->value);
        self::assertSame('config:explain', CommandName::ConfigExplain->value);
    }

    public function testCommandNameSupportsMethods(): void
    {
        self::assertTrue(CommandName::Detect->supportsPaths());
        self::assertFalse(CommandName::Detect->supportsDryRun());
        self::assertTrue(CommandName::Detect->supportsFormat());
        self::assertFalse(CommandName::ConfigValidate->supportsPaths());
        self::assertFalse(CommandName::ConfigValidate->supportsDryRun());
        self::assertTrue(CommandName::ConfigValidate->supportsFormat());
        self::assertTrue(CommandName::Fix->supportsPaths());
        self::assertTrue(CommandName::Fix->supportsDryRun());
        self::assertFalse(CommandName::Fix->supportsFormat());
    }

    public function testOutputFormatValues(): void
    {
        $formats = ['json', 'text', 'not-a-format'];
        $expected = [true, true, false];
        foreach ($formats as $i => $format) {
            self::assertSame($expected[$i], OutputFormat::isValid($format));
        }
    }

    public function testDiagnosticCodeValues(): void
    {
        self::assertSame('DIC_USAGE_INVALID', DiagnosticCode::UsageInvalid->value);
        self::assertSame('DIC_CONFIG_READ', DiagnosticCode::ConfigRead->value);
        self::assertSame('DIC_CONFIG_INVALID', DiagnosticCode::ConfigInvalid->value);
        self::assertSame('DIC_PATH_INVALID', DiagnosticCode::PathInvalid->value);
        self::assertSame('DIC_DISCOVERY_EMPTY', DiagnosticCode::DiscoveryEmpty->value);
        self::assertSame('DIC_INPUT_LIMIT', DiagnosticCode::InputLimit->value);
        self::assertSame('DIC_PARSE_FAILED', DiagnosticCode::ParseFailed->value);
        self::assertSame('DIC_REPORT_LIMIT', DiagnosticCode::ReportLimit->value);
        self::assertSame('DIC_INTERNAL', DiagnosticCode::Internal->value);
        self::assertCount(16, DiagnosticCode::cases());
    }
}

#[CoversClass(Change::class)]
#[CoversClass(Finding::class)]
#[CoversClass(Diagnostic::class)]
final class ValueObjectTest extends TestCase
{
    public function testChangeConstruction(): void
    {
        $change = new Change('src/Example.php', 'rewrite');
        self::assertSame('src/Example.php', $change->path);
        self::assertSame('rewrite', $change->kind);
    }

    public function testFindingConstruction(): void
    {
        $finding = new Finding('src/Example.php', 42, 'array_key');
        self::assertSame('src/Example.php', $finding->path);
        self::assertSame(42, $finding->line);
        self::assertSame('array_key', $finding->role);
    }

    public function testChangeRejectsInvalidPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Change('../secret', 'rewrite');
    }

    public function testChangeRejectsInvalidKind(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Change('src/file.php', 'bad kind');
    }

    public function testFindingRejectsInvalidPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Finding('../secret');
    }

    public function testFindingRejectsInvalidRole(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Finding(role: 'bad role');
    }

    public function testChangeJsonSerialize(): void
    {
        $change = new Change('src/Example.php', 'rewrite');
        self::assertSame(['path' => 'src/Example.php', 'kind' => 'rewrite'], $change->jsonSerialize());
    }

    public function testFindingJsonSerialize(): void
    {
        $finding = new Finding('src/Example.php', 42, 'array_key');
        self::assertSame(['path' => 'src/Example.php', 'line' => 42, 'role' => 'array_key'], $finding->jsonSerialize());
    }

    public function testFindingJsonSerializeWithNulls(): void
    {
        $finding = new Finding();
        self::assertSame(['path' => null, 'line' => null, 'role' => null], $finding->jsonSerialize());
    }

    public function testDiagnosticJsonSerialize(): void
    {
        $diagnostic = new Diagnostic(DiagnosticCode::Internal);
        self::assertSame(['code' => 'DIC_INTERNAL'], $diagnostic->jsonSerialize());
    }
}

#[CoversClass(Result::class)]
final class ResultFullTest extends TestCase
{
    public function testResultSerialization(): void
    {
        $result = new Result(
            CommandName::Detect,
            Status::Success,
            true,
            counts: ['files' => 3],
            findings: [new Finding('src/a.php', 1, 'key')],
            changes: [new Change('src/b.php', 'rewrite')],
        );
        $json = json_encode($result, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"command":"detect"', $json);
        self::assertStringContainsString('"status":"success"', $json);
        self::assertStringContainsString('"complete":true', $json);
    }

    public function testResultJsonIncludesConfiguration(): void
    {
        $explanation = new ConfigurationExplanation(
            ['paths' => ['src']],
            ['paths' => 'default'],
        );
        $result = new Result(
            CommandName::ConfigExplain,
            Status::Success,
            true,
            configuration: $explanation,
        );
        $json = json_encode($result, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"configuration"', $json);
    }
}

#[CoversClass(Request::class)]
final class RequestFullTest extends TestCase
{
    public function testRequestJsonSerialization(): void
    {
        $request = new Request(CommandName::Detect, ['src'], 'config.json', null, ['vendor'], 'json');
        $json = json_encode($request, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"command":"detect"', $json);
        self::assertStringContainsString('"paths":["src"]', $json);
        self::assertStringContainsString('"config":"config.json"', $json);
        self::assertStringContainsString('"dryRun":null', $json);
        self::assertStringContainsString('"excludes":["vendor"]', $json);
        self::assertStringContainsString('"format":"json"', $json);
    }

    public function testRequestNullFieldsAreAbsent(): void
    {
        $request = new Request(CommandName::Detect);
        $json = json_encode($request, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"paths":null', $json);
        self::assertStringContainsString('"config":null', $json);
    }
}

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
