<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

enum ApplicationStatus: string
{
    case NotAttempted = 'not_attempted';
    case Complete = 'complete';
    case Partial = 'partial';
    case Uncertain = 'uncertain';
}
