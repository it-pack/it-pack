<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Report;

interface ConsoleReportLimitInterface
{
    public const int DEFAULT_BYTES = 10485760;

    public const int MAX_BYTES = 67108864;

    public int $consoleReportMaxBytes { get; }
}
