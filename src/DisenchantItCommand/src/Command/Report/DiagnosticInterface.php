<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

use JsonSerializable;

interface DiagnosticInterface extends JsonSerializable
{
    public DiagnosticCode $code {
        get;
    }
}
