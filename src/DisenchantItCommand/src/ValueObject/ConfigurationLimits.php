<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\ValueObject;

/**
 * Single source of truth for the numeric and length limits shared by the
 * published draft-04 file schema and the merged-graph Nette schema.
 *
 * The draft-04 `schema/configuration.schema.json` cannot reference PHP
 * constants, so `ConfigurationLimitsParityTest` asserts that the published
 * schema declares exactly these bounds. A one-sided change therefore fails
 * the test instead of silently letting a value pass one validator and fail
 * the other.
 */
interface ConfigurationLimits
{
    public const int PATH_MAX_BYTES = 4096;

    public const int LIST_MAX_ITEMS = 1000;

    public const int MAX_HEREDOC_BODY_CHARS = 1000000;

    public const int MIN_OCCURRENCES_MIN = 1;

    public const int MIN_OCCURRENCES_MAX = 999999;

    public const int MAX_FINDINGS_MIN = 1;

    public const int MAX_FINDINGS_MAX = 10000;

    public const int MAX_REPORT_BYTES_MIN = 1;

    public const int MAX_REPORT_BYTES_MAX = 67108864;

    public const int MAX_DIAGNOSTICS_MIN = 1;

    public const int MAX_DIAGNOSTICS_MAX = 1000;

    public const int MAX_RECORDER_EVENTS_MIN = 1;

    public const int MAX_RECORDER_EVENTS_MAX = 100000;
}
