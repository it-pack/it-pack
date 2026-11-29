<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

enum Status: string
{
    case Success = 'success';
    case Invalid = 'invalid';
    case Failed = 'failed';
    case Interrupted = 'interrupted';
}
