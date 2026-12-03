<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Codeception\Attribute\DataProvider;
use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\Report\ConfigurationExplanation;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\ResultFactory;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\Request;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use ItPack\DisenchantItCommand\Command\UseCase\ConfigurationUseCase;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use ValueError;

#[CoversClass(ConfigurationUseCase::class)]
final class ConfigurationUseCaseTest extends TestCase
{
    public function testUseCaseAcceptsRequestContract(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn([
            'values' => [
                'output' => ['format' => 'text', 'includeSourceDetails' => false],
                'promotion' => ['fqcn' => false],
                'verification' => ['syntax' => false],
                'semconv' => ['enabled' => false, 'path' => null],
                'minOccurrences' => 1,
            ],
            'origins' => [],
        ]);

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir(), resultFactory: new ResultFactory('text'));
        $request = new Request(CommandName::ConfigValidate);

        $result = $useCase($request);

        self::assertInstanceOf(ResultInterface::class, $result);
        self::assertSame(Status::Success, $result->status);
        self::assertTrue($result->complete);
    }

    /**
     * @param ?list<string> $paths
     * @param ?list<string> $excludes
     */
    #[DataProvider('unsupportedRequestFields')]
    public function testRejectsUnsupportedFieldsBeforeResolving(
        CommandName $command,
        ?array $paths,
        ?array $excludes,
        ?bool $dryRun,
    ): void {
        $resolver = $this->createMock(ConfigurationResolverInterface::class);
        $resolver->expects($this->never())->method('resolve');
        $request = new class ($command, $paths, $excludes, $dryRun) implements RequestInterface {
            public ?string $config = null;

            public ?string $format = 'json';

            /**
             * @param ?list<string> $paths
             * @param ?list<string> $excludes
             */
            public function __construct(
                public CommandName $command,
                public ?array $paths,
                public ?array $excludes,
                public ?bool $dryRun,
            ) {
            }
        };

        $result = new ConfigurationUseCase(
            $resolver,
            sys_get_temp_dir(),
            resultFactory: new ResultFactory('json'),
        )($request);

        self::assertSame(Status::Invalid, $result->status);
        self::assertFalse($result->complete);
        self::assertSame(DiagnosticCode::ConfigInvalid, $result->diagnostics[0]->code);
        self::assertSame('json', $result->outputFormat);
    }

    /** @return iterable<string, array{CommandName, ?list<string>, ?list<string>, ?bool}> */
    public static function unsupportedRequestFields(): iterable
    {
        yield 'validate empty paths' => [CommandName::ConfigValidate, [], null, null];
        yield 'explain paths' => [CommandName::ConfigExplain, ['src'], null, null];
        yield 'validate excludes' => [CommandName::ConfigValidate, null, ['vendor'], null];
        yield 'explain empty excludes' => [CommandName::ConfigExplain, null, [], null];
        yield 'validate false dry run' => [CommandName::ConfigValidate, null, null, false];
        yield 'explain true dry run' => [CommandName::ConfigExplain, null, null, true];
    }

    public function testExplainRedactsValuesAndPreservesOrigins(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn([
            'values' => [
                'paths' => ['src'],
                'secret' => 'value',
                'output' => ['format' => 'text', 'includeSourceDetails' => false],
                'promotion' => ['fqcn' => false],
                'verification' => ['syntax' => false],
                'semconv' => ['enabled' => false, 'path' => null],
                'minOccurrences' => 1,
            ],
            'origins' => ['paths' => 'file', 'secret' => 'environment'],
        ]);

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir(), resultFactory: new ResultFactory('text'));
        $request = new Request(CommandName::ConfigExplain);

        $result = $useCase($request);

        self::assertSame(Status::Success, $result->status);
        self::assertInstanceOf(
            ConfigurationExplanation::class,
            $result->configuration,
        );
    }

    public function testValidateDoesNotExposeConfigurationValues(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn([
            'values' => [
                'secret' => 'value',
                'output' => ['format' => 'text', 'includeSourceDetails' => false],
                'promotion' => ['fqcn' => false],
                'verification' => ['syntax' => false],
                'semconv' => ['enabled' => false, 'path' => null],
                'minOccurrences' => 1,
            ],
            'origins' => ['secret' => 'environment'],
        ]);

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir(), resultFactory: new ResultFactory('text'));
        $request = new Request(CommandName::ConfigValidate);

        $result = $useCase($request);

        self::assertSame(Status::Success, $result->status);
        self::assertNull($result->configuration);
    }

    public function testInjectedFormatOverridesRequestAndConfiguration(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn([
            'values' => ['output' => ['format' => 'text']],
            'origins' => ['output' => 'file'],
        ]);

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir(), resultFactory: new ResultFactory('json'));
        $request = new Request(CommandName::ConfigExplain, format: 'text');

        $result = $useCase($request);

        self::assertSame(Status::Success, $result->status);
        self::assertSame('json', $result->outputFormat);
    }

    public function testErrorsAreCategorizedWithoutExceptionMessages(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willThrowException(new RuntimeException('secret detail'));

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir(), resultFactory: new ResultFactory('text'));
        $request = new Request(CommandName::ConfigExplain);

        $result = $useCase($request);

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::ConfigRead, $result->diagnostics[0]->code);
        self::assertSame('text', $result->outputFormat);
        self::assertStringNotContainsString('secret', (string) json_encode($result->diagnostics[0]));
    }

    #[DataProvider('failureCases')]
    public function testFailureAssemblyPreservesDiagnosticsAndPrivacy(
        Throwable $exception,
        ?string $format,
        Status $status,
        DiagnosticCode $diagnostic,
        string $expectedFormat,
    ): void {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willThrowException($exception);
        $request = new class ($format) implements RequestInterface {
            public CommandName $command = CommandName::ConfigExplain;

            public ?array $paths = null;

            public ?string $config = null;

            public ?bool $dryRun = null;

            public ?array $excludes = null;

            public function __construct(public ?string $format)
            {
            }
        };

        $result = new ConfigurationUseCase(
            $resolver,
            sys_get_temp_dir(),
            resultFactory: new ResultFactory($expectedFormat),
        )($request);

        self::assertSame(CommandName::ConfigExplain, $result->command);
        self::assertSame($status, $result->status);
        self::assertFalse($result->complete);
        self::assertCount(1, $result->diagnostics);
        self::assertSame($diagnostic, $result->diagnostics[0]->code);
        self::assertSame($expectedFormat, $result->outputFormat);
        self::assertNull($result->configuration);
        self::assertStringNotContainsString('secret detail', json_encode($result, JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{Throwable, ?string, Status, DiagnosticCode, string}> */
    public static function failureCases(): iterable
    {
        yield 'invalid argument with json' => [
            new InvalidArgumentException('secret detail'), 'json', Status::Invalid,
            DiagnosticCode::ConfigInvalid, 'json',
        ];
        yield 'value error without format' => [
            new ValueError('secret detail'), null, Status::Invalid, DiagnosticCode::ConfigInvalid, 'text',
        ];
        yield 'read failure with json' => [
            new RuntimeException('secret detail'), 'json', Status::Failed, DiagnosticCode::ConfigRead, 'json',
        ];
        yield 'internal failure with json' => [
            new LogicException('secret detail'), 'json', Status::Failed, DiagnosticCode::Internal, 'json',
        ];
        yield 'invalid format on invalid configuration' => [
            new InvalidArgumentException('secret detail'), 'secret detail', Status::Invalid,
            DiagnosticCode::ConfigInvalid, 'text',
        ];
        yield 'invalid format on read failure' => [
            new RuntimeException('secret detail'), 'secret detail', Status::Failed, DiagnosticCode::ConfigRead, 'text',
        ];
        yield 'invalid format on internal failure' => [
            new LogicException('secret detail'), 'secret detail', Status::Failed, DiagnosticCode::Internal, 'text',
        ];
    }

    public function testUnsupportedCommandThrowsInvalidArgument(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir(), resultFactory: new ResultFactory('text'));
        $request = new Request(CommandName::Detect);

        $this->expectException(InvalidArgumentException::class);
        $useCase($request);
    }

    public function testInvalidRequestFormatProducesConfigInvalidDiagnostic(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willThrowException(new ValueError('bad'));

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir(), resultFactory: new ResultFactory('text'));
        $request = new Request(CommandName::ConfigValidate);

        $result = $useCase($request);

        self::assertSame(Status::Invalid, $result->status);
        self::assertSame(DiagnosticCode::ConfigInvalid, $result->diagnostics[0]->code);
        self::assertSame('text', $result->outputFormat);
    }

    public function testThrowableIsReportedAsInternal(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willThrowException(new LogicException('secret'));

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir(), resultFactory: new ResultFactory('text'));
        $request = new Request(CommandName::ConfigExplain);

        $result = $useCase($request);

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::Internal, $result->diagnostics[0]->code);
        self::assertSame('text', $result->outputFormat);
        self::assertStringNotContainsString('secret', (string) json_encode($result->diagnostics[0]));
    }

    public function testInvalidOutputConfigurationThrowsInvalid(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn([
            'values' => [
                'output' => 'not-an-array',
                'promotion' => ['fqcn' => false],
                'verification' => ['syntax' => false],
                'semconv' => ['enabled' => false, 'path' => null],
                'minOccurrences' => 1,
            ],
            'origins' => [],
        ]);

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir(), resultFactory: new ResultFactory('text'));
        $request = new Request(CommandName::ConfigExplain);

        $result = $useCase($request);

        self::assertSame(Status::Invalid, $result->status);
        self::assertSame(DiagnosticCode::ConfigInvalid, $result->diagnostics[0]->code);
    }

    public function testInvalidFormatFromConfigThrowsInvalid(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn([
            'values' => [
                'output' => ['format' => 'invalid-format', 'includeSourceDetails' => false],
                'promotion' => ['fqcn' => false],
                'verification' => ['syntax' => false],
                'semconv' => ['enabled' => false, 'path' => null],
                'minOccurrences' => 1,
            ],
            'origins' => [],
        ]);

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir(), resultFactory: new ResultFactory('text'));
        $request = new Request(CommandName::ConfigExplain);

        $result = $useCase($request);

        self::assertSame(Status::Invalid, $result->status);
        self::assertSame(DiagnosticCode::ConfigInvalid, $result->diagnostics[0]->code);
    }

    public function testInvalidArgumentWithValidFormat(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willThrowException(new InvalidArgumentException('bad'));

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir(), resultFactory: new ResultFactory('json'));
        $request = new Request(CommandName::ConfigExplain, format: 'json');

        $result = $useCase($request);

        self::assertSame(Status::Invalid, $result->status);
        self::assertSame('json', $result->outputFormat);
    }

    public function testRuntimeExceptionWithValidFormat(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willThrowException(new RuntimeException('read failed'));

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir(), resultFactory: new ResultFactory('text'));
        $request = new Request(CommandName::ConfigExplain, format: 'text');

        $result = $useCase($request);

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::ConfigRead, $result->diagnostics[0]->code);
        self::assertSame('text', $result->outputFormat);
    }
}
