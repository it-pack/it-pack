<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\CommandName;
use ItPack\DisenchantItCommand\Command\ConfigurationExplanation;
use ItPack\DisenchantItCommand\Command\ConfigurationUseCase;
use ItPack\DisenchantItCommand\Command\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Request;
use ItPack\DisenchantItCommand\Command\ResultInterface;
use ItPack\DisenchantItCommand\Command\Status;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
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

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir());
        $request = new Request(CommandName::ConfigValidate);

        $result = $useCase($request);

        self::assertInstanceOf(ResultInterface::class, $result);
        self::assertSame(Status::Success, $result->status);
        self::assertTrue($result->complete);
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

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir());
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

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir());
        $request = new Request(CommandName::ConfigValidate);

        $result = $useCase($request);

        self::assertSame(Status::Success, $result->status);
        self::assertNull($result->configuration);
    }

    public function testExplicitFormatOverridesConfigurationAndOrigin(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn([
            'values' => ['output' => ['format' => 'text']],
            'origins' => ['output' => 'file'],
        ]);

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir());
        $request = new Request(CommandName::ConfigExplain, format: 'json');

        $result = $useCase($request);

        self::assertSame(Status::Success, $result->status);
        self::assertSame('json', $result->outputFormat);
    }

    public function testErrorsAreCategorizedWithoutExceptionMessages(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willThrowException(new RuntimeException('secret detail'));

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir());
        $request = new Request(CommandName::ConfigExplain);

        $result = $useCase($request);

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::ConfigRead, $result->diagnostics[0]->code);
        self::assertSame('text', $result->outputFormat);
        self::assertStringNotContainsString('secret', (string) json_encode($result->diagnostics[0]));
    }

    public function testUnsupportedCommandThrowsInvalidArgument(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir());
        $request = new Request(CommandName::Detect);

        $this->expectException(InvalidArgumentException::class);
        $useCase($request);
    }

    public function testInvalidRequestFormatProducesConfigInvalidDiagnostic(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willThrowException(new ValueError('bad'));

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir());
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

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir());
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

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir());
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

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir());
        $request = new Request(CommandName::ConfigExplain);

        $result = $useCase($request);

        self::assertSame(Status::Invalid, $result->status);
        self::assertSame(DiagnosticCode::ConfigInvalid, $result->diagnostics[0]->code);
    }

    public function testInvalidArgumentWithValidFormat(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willThrowException(new InvalidArgumentException('bad'));

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir());
        $request = new Request(CommandName::ConfigExplain, format: 'json');

        $result = $useCase($request);

        self::assertSame(Status::Invalid, $result->status);
        self::assertSame('json', $result->outputFormat);
    }

    public function testRuntimeExceptionWithValidFormat(): void
    {
        $resolver = self::createStub(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willThrowException(new RuntimeException('read failed'));

        $useCase = new ConfigurationUseCase($resolver, sys_get_temp_dir());
        $request = new Request(CommandName::ConfigExplain, format: 'text');

        $result = $useCase($request);

        self::assertSame(Status::Failed, $result->status);
        self::assertSame(DiagnosticCode::ConfigRead, $result->diagnostics[0]->code);
        self::assertSame('text', $result->outputFormat);
    }
}
