<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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

    /** @return array<string, array{CommandName, bool, bool, bool, bool, bool}> */
    public static function commandCapabilities(): array
    {
        return [
            'detect' => [CommandName::Detect, true, true, false, true, false],
            'check' => [CommandName::Check, false, true, false, true, false],
            'fix' => [CommandName::Fix, false, true, true, true, false],
            'validate' => [CommandName::ConfigValidate, true, false, false, true, false],
            'explain' => [CommandName::ConfigExplain, true, false, false, true, false],
            'init' => [CommandName::Init, true, false, false, false, true],
        ];
    }

    #[DataProvider('commandCapabilities')]
    #[CodeceptionDataProvider('commandCapabilities')]
    public function testCommandCapabilities(
        CommandName $name,
        bool $format,
        bool $paths,
        bool $dryRun,
        bool $config,
        bool $directory,
    ): void {
        self::assertSame($format, $name->supportsFormat());
        self::assertSame($paths, $name->supportsPaths());
        self::assertSame($dryRun, $name->supportsDryRun());
        self::assertSame($config, $name->supportsConfig());
        self::assertSame($directory, $name->supportsDirectory());
    }

    /** @return array<string, array{string, bool}> */
    public static function outputFormats(): array
    {
        return [
            'json' => ['json', true],
            'text' => ['text', true],
            'invalid' => ['not-a-format', false],
        ];
    }

    #[DataProvider('outputFormats')]
    #[CodeceptionDataProvider('outputFormats')]
    public function testOutputFormatValues(string $format, bool $expected): void
    {
        self::assertSame($expected, OutputFormat::isValid($format));
    }

    public function testDiagnosticCodeValues(): void
    {
        self::assertSame('DIC_USAGE_INVALID', DiagnosticCode::UsageInvalid->value);
        self::assertSame('DIC_CONFIG_READ', DiagnosticCode::ConfigRead->value);
        self::assertSame('DIC_CONFIG_INVALID', DiagnosticCode::ConfigInvalid->value);
        self::assertSame('DIC_CONFIG_WRITE', DiagnosticCode::ConfigWrite->value);
        self::assertSame('DIC_PATH_INVALID', DiagnosticCode::PathInvalid->value);
        self::assertSame('DIC_DISCOVERY_EMPTY', DiagnosticCode::DiscoveryEmpty->value);
        self::assertSame('DIC_INPUT_LIMIT', DiagnosticCode::InputLimit->value);
        self::assertSame('DIC_PARSE_FAILED', DiagnosticCode::ParseFailed->value);
        self::assertSame('DIC_NAME_COLLISION', DiagnosticCode::NameCollision->value);
        self::assertSame('DIC_REPORT_LIMIT', DiagnosticCode::ReportLimit->value);
        self::assertSame('DIC_INTERNAL', DiagnosticCode::Internal->value);
        self::assertCount(24, DiagnosticCode::cases());
    }
}
