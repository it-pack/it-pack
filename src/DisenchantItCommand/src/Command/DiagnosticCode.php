<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

enum DiagnosticCode: string
{
    case UsageInvalid = 'DIC_USAGE_INVALID';
    case ConfigRead = 'DIC_CONFIG_READ';
    case ConfigInvalid = 'DIC_CONFIG_INVALID';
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
}
