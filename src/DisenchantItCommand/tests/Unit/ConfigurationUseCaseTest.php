<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\CommandName;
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
use Tests\Support\ConfigurationRequestFixture;
use ValueError;

#[CoversClass(ConfigurationUseCase::class)]
final class ConfigurationUseCaseTest extends TestCase
{
    public function testUseCaseAcceptsRequestContract(): void
    {
        $resolver = $this->createMock(ConfigurationResolverInterface::class);
        $resolver->expects($this->once())->method('resolve')
            ->with('/project', 'config.json', [])
            ->willReturn(['values' => ['output' => ['format' => 'json']], 'origins' => []]);
        $request = new ConfigurationRequestFixture();

        $result = new ConfigurationUseCase($resolver, '/project')($request);
        self::assertInstanceOf(ResultInterface::class, $result);
        self::assertSame(Status::Success, $result->status);
    }

    public function testExplainRedactsValuesAndPreservesOrigins(): void
    {
        $resolver = $this->createMock(ConfigurationResolverInterface::class);
        $resolver->expects($this->once())->method('resolve')
            ->with('/project', 'private.json', ['DISENCHANT_MIN_OCCURRENCES' => '2'])
            ->willReturn([
                'values' => [
                    'paths' => ['secret-path'], 'minOccurrences' => 2,
                    'semconv' => ['path' => 'secret-token'], 'output' => ['format' => 'text'],
                ],
                'origins' => ['paths' => 'file', 'minOccurrences' => 'environment', 'semconv.path' => 'file'],
            ]);
        $result = new ConfigurationUseCase($resolver, '/project', ['DISENCHANT_MIN_OCCURRENCES' => '2'])(
            new Request(CommandName::ConfigExplain, config: 'private.json'),
        );
        self::assertSame(Status::Success, $result->status);
        self::assertNotNull($result->configuration);
        $entries = $result->configuration->jsonSerialize();
        self::assertSame(['value' => '[redacted]', 'origin' => 'file'], $entries['paths']);
        self::assertSame(['value' => '[redacted]', 'origin' => 'file'], $entries['semconv.path']);
        self::assertSame(['value' => 2, 'origin' => 'environment'], $entries['minOccurrences']);
        self::assertStringNotContainsString('secret', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testValidateDoesNotExposeConfiguration(): void
    {
        $resolver = $this->createMock(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn([
            'values' => ['paths' => ['secret'], 'output' => ['format' => 'text']], 'origins' => [],
        ]);
        $result = new ConfigurationUseCase($resolver, '/project')(new Request(CommandName::ConfigValidate));
        self::assertSame(Status::Success, $result->status);
        self::assertNull($result->configuration);
        self::assertStringNotContainsString('secret', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testExplicitFormatOverridesConfigurationAndOrigin(): void
    {
        $resolver = $this->createMock(ConfigurationResolverInterface::class);
        $resolver->method('resolve')->willReturn([
            'values' => ['output' => ['format' => 'text']], 'origins' => ['output.format' => 'file'],
        ]);
        $case = new ConfigurationUseCase($resolver, '/project');
        $configured = $case(new Request(CommandName::ConfigExplain));
        self::assertSame('text', $configured->outputFormat);
        $overridden = $case(new Request(CommandName::ConfigExplain, format: 'json'));
        self::assertSame('json', $overridden->outputFormat);
        self::assertNotNull($overridden->configuration);
        self::assertSame(
            ['value' => 'json', 'origin' => 'cli'],
            $overridden->configuration->jsonSerialize()['output.format'],
        );
    }

    public function testErrorsAreCategorizedWithoutExceptionMessages(): void
    {
        foreach ([
            [new InvalidArgumentException('secret'), Status::Invalid, DiagnosticCode::ConfigInvalid],
            [new ValueError('secret'), Status::Invalid, DiagnosticCode::ConfigInvalid],
            [new RuntimeException('secret'), Status::Failed, DiagnosticCode::ConfigRead],
            [new LogicException('secret'), Status::Failed, DiagnosticCode::Internal],
        ] as [$error, $status, $code]) {
            $resolver = $this->createMock(ConfigurationResolverInterface::class);
            $resolver->method('resolve')->willThrowException($error);
            $result = new ConfigurationUseCase($resolver, '/project')(new Request(CommandName::ConfigExplain));
            self::assertSame($status, $result->status);
            self::assertSame($code, $result->diagnostics[0]->code);
            self::assertStringNotContainsString('secret', json_encode($result, JSON_THROW_ON_ERROR));
        }
    }
}
