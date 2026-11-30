<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use ItPack\DisenchantItCommand\Command\CommandName;
use ItPack\DisenchantItCommand\Command\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\OutputFormat;
use PHPUnit\Framework\Attributes\CoversClass;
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
