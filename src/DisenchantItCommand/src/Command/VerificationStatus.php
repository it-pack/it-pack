<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

enum VerificationStatus: string
{
    case NotAttempted = 'not_attempted';
    case Passed = 'passed';
    case Failed = 'failed';
}
