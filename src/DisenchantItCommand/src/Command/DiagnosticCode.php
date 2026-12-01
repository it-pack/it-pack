<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

enum DiagnosticCode: string
{
    case UsageInvalid = 'DIC_USAGE_INVALID';
    case ConfigRead = 'DIC_CONFIG_READ';
    case ConfigInvalid = 'DIC_CONFIG_INVALID';
    case ConfigWrite = 'DIC_CONFIG_WRITE';
    case PathInvalid = 'DIC_PATH_INVALID';
    case DiscoveryEmpty = 'DIC_DISCOVERY_EMPTY';
    case InputLimit = 'DIC_INPUT_LIMIT';
    case ParseFailed = 'DIC_PARSE_FAILED';
    case PlanFailed = 'DIC_PLAN_FAILED';
    case PlanLimit = 'DIC_PLAN_LIMIT';
    case VerifyFailed = 'DIC_VERIFY_FAILED';
    case ConcurrentChange = 'DIC_CONCURRENT_CHANGE';
    case ApplyFailed = 'DIC_APPLY_FAILED';
    case ReportLimit = 'DIC_REPORT_LIMIT';
    case OutputFailed = 'DIC_OUTPUT_FAILED';
    case Interrupted = 'DIC_INTERRUPTED';
    case Internal = 'DIC_INTERNAL';

    public function message(): string
    {
        return match ($this) {
            self::UsageInvalid => 'Invalid command or options. Use --help for usage.',
            self::ConfigRead => 'The configuration could not be read.',
            self::ConfigInvalid => 'The configuration is invalid.',
            self::ConfigWrite => 'The configuration could not be written.',
            self::PathInvalid => 'A specified path is invalid or inaccessible.',
            self::DiscoveryEmpty => 'No source files were found.',
            self::InputLimit => 'The input exceeds the allowed limit.',
            self::ParseFailed => 'A source file could not be parsed.',
            self::PlanFailed => 'The changes could not be planned.',
            self::PlanLimit => 'The planned changes exceed the allowed limit.',
            self::VerifyFailed => 'The changes could not be verified.',
            self::ConcurrentChange => 'A file changed during the operation.',
            self::ApplyFailed => 'The changes could not be applied.',
            self::ReportLimit => 'The report exceeds the allowed size.',
            self::OutputFailed => 'The output could not be written.',
            self::Interrupted => 'The operation was interrupted.',
            self::Internal => 'An unexpected error occurred.',
        };
    }
}
