<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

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
        return [
            self::UsageInvalid->value => 'Invalid command or options. Use --help for usage.',
            self::ConfigRead->value => 'The configuration could not be read.',
            self::ConfigInvalid->value => 'The configuration is invalid.',
            self::ConfigWrite->value => 'The configuration could not be written.',
            self::PathInvalid->value => 'A specified path is invalid or inaccessible.',
            self::DiscoveryEmpty->value => 'No source files were found.',
            self::InputLimit->value => 'The input exceeds the allowed limit.',
            self::ParseFailed->value => 'A source file could not be parsed.',
            self::PlanFailed->value => 'The changes could not be planned.',
            self::PlanLimit->value => 'The planned changes exceed the allowed limit.',
            self::VerifyFailed->value => 'The changes could not be verified.',
            self::ConcurrentChange->value => 'A file changed during the operation.',
            self::ApplyFailed->value => 'The changes could not be applied.',
            self::ReportLimit->value => 'The report exceeds the allowed size.',
            self::OutputFailed->value => 'The output could not be written.',
            self::Interrupted->value => 'The operation was interrupted.',
            self::Internal->value => 'An unexpected error occurred.',
        ][$this->value];
    }
}
