<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

enum VerificationStatus: string
{
    case NotAttempted = 'not_attempted';
    case Passed = 'passed';
    case Failed = 'failed';
}
