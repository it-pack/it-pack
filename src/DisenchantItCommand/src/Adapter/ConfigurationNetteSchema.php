<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use ItPack\ConfigureIt\Adapter\NativeConfigurationSchema;
use ItPack\ConfigureIt\Adapter\Processor;
use ItPack\ConfigureIt\ValueObject\ValidationResultFactory;
use ItPack\DisenchantItCommand\ValueObject\ConfigurationLimits;
use Nette\Schema\Elements\ArrayType;
use Nette\Schema\Expect;

/**
 * Builds the strict Nette Schema for the resolved configuration graph.
 *
 * Validates the resolved graph alongside the published draft-04 JSON Schema.
 * Path lengths use the resolver's byte limit. `NativeConfigurationSchema`
 * already implements `ConfigurationSchemaInterface` and
 * `DeclaresScalarTypesInterface`.
 */
final readonly class ConfigurationNetteSchema
{
    private const string FIELD_VERSION = 'version';

    private const string FIELD_PATHS = 'paths';

    private const string FIELD_EXCLUDE = 'exclude';

    private const string FIELD_MIN_OCCURRENCES = 'minOccurrences';

    private const string FIELD_PROMOTION = 'promotion';

    private const string FIELD_OUTPUT = 'output';

    private const string FIELD_VERIFICATION = 'verification';

    private const string FIELD_SEMCONV = 'semconv';

    private function __construct()
    {
    }

    public static function create(): NativeConfigurationSchema
    {
        // Nette otherwise normalizes explicit null structures and lists to empty values.
        $rejectNullSection = static fn (mixed $value): mixed => $value ?? false;
        $scopeList = static fn (): ArrayType => Expect::listOf(Expect::string()->assert(
            static fn (mixed $value): bool => is_string($value) && $value !== ''
                && strlen($value) <= ConfigurationLimits::PATH_MAX_BYTES,
            'scope item must be a non-empty bounded string',
        ))->before($rejectNullSection)->assert(
            static fn (mixed $value): bool => is_array($value) && count($value) <= ConfigurationLimits::LIST_MAX_ITEMS,
            'scope list exceeds the item limit',
        );
        $schema = Expect::structure([
            self::FIELD_VERSION => Expect::int()->required()->assert(
                static fn (mixed $value): bool => $value === 1,
                'version must be 1',
            ),
            self::FIELD_PATHS => Expect::listOf(
                Expect::string()->assert(
                    static fn (mixed $value): bool => is_string($value) && $value !== ''
                        && strlen($value) <= ConfigurationLimits::PATH_MAX_BYTES,
                    'path must contain between 1 and ' . ConfigurationLimits::PATH_MAX_BYTES . ' bytes',
                )->assert(
                    static fn (mixed $value): bool => is_string($value)
                        && preg_match('/[\x00-\x1f\x7f]/', $value) !== 1,
                    'path must not contain control characters',
                )->assert(
                    static fn (mixed $value): bool => is_string($value) && !str_contains($value, '://'),
                    'path must not contain ://',
                ),
            )->before($rejectNullSection)->assert(
                static fn (mixed $value): bool => is_array($value)
                    && count($value) <= ConfigurationLimits::LIST_MAX_ITEMS,
                'paths must not exceed ' . ConfigurationLimits::LIST_MAX_ITEMS . ' items',
            ),
            self::FIELD_EXCLUDE => Expect::listOf(
                Expect::string()->assert(
                    static fn (mixed $value): bool => is_string($value) && $value !== ''
                        && strlen($value) <= ConfigurationLimits::PATH_MAX_BYTES,
                    'exclusion must contain between 1 and ' . ConfigurationLimits::PATH_MAX_BYTES . ' bytes',
                )->assert(
                    static fn (mixed $value): bool => is_string($value)
                        && preg_match('/[\x00-\x1f\x7f]/', $value) !== 1,
                    'exclusion must not contain control characters',
                )->assert(
                    static fn (mixed $value): bool => is_string($value) && !str_contains($value, '://'),
                    'exclusion must not contain ://',
                ),
            )->before($rejectNullSection)->assert(
                static fn (mixed $value): bool => is_array($value)
                    && count($value) <= ConfigurationLimits::LIST_MAX_ITEMS,
                'exclude must not exceed ' . ConfigurationLimits::LIST_MAX_ITEMS . ' items',
            ),
            self::FIELD_MIN_OCCURRENCES => Expect::int()->assert(
                static fn (mixed $value): bool => is_int($value)
                    && $value >= ConfigurationLimits::MIN_OCCURRENCES_MIN
                    && $value <= ConfigurationLimits::MIN_OCCURRENCES_MAX,
                'minOccurrences must be between ' . ConfigurationLimits::MIN_OCCURRENCES_MIN . ' and '
                    . ConfigurationLimits::MIN_OCCURRENCES_MAX,
            ),
            'naming' => Expect::structure([
                'prefix' => Expect::string()->assert(self::validAffix(...), 'invalid naming prefix'),
                'suffix' => Expect::string()->assert(self::validAffix(...), 'invalid naming suffix'),
                'casing' => Expect::anyOf('none', 'upper_snake', 'lower_snake'),
            ])->before($rejectNullSection),
            'dictionary' => Expect::arrayOf(Expect::string()->assert(
                static fn (mixed $value): bool => is_string($value) && strlen($value) <= 128
                    && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $value) === 1,
                'invalid dictionary name',
            ))->before($rejectNullSection)->assert(
                static fn (mixed $value): bool => is_array($value)
                    && count($value) <= ConfigurationLimits::LIST_MAX_ITEMS,
                'dictionary exceeds the item limit',
            )->assert(
                static fn (mixed $value): bool => is_array($value) && self::validDictionaryKeys($value),
                'invalid dictionary key',
            ),
            'scope' => Expect::structure([
                'includePaths' => $scopeList(),
                'excludePaths' => $scopeList(),
                'excludeLiteralValues' => $scopeList(),
                'ignoreTests' => Expect::bool(),
                'maxHeredocBodyChars' => Expect::int()->assert(
                    static fn (mixed $value): bool => is_int($value) && $value >= 0
                        && $value <= ConfigurationLimits::MAX_HEREDOC_BODY_CHARS,
                    'invalid heredoc limit',
                ),
            ])->before($rejectNullSection),
            self::FIELD_PROMOTION => Expect::structure([
                'fqcn' => Expect::bool(),
                'flagSets' => Expect::bool(),
                'backedEnums' => Expect::bool(),
            ])->before($rejectNullSection),
            self::FIELD_OUTPUT => Expect::structure([
                'format' => Expect::anyOf('text', 'json'),
                'includeSourceDetails' => Expect::bool(),
                'maxFindings' => Expect::int()->assert(
                    static fn (mixed $value): bool => is_int($value)
                        && $value >= ConfigurationLimits::MAX_FINDINGS_MIN
                        && $value <= ConfigurationLimits::MAX_FINDINGS_MAX,
                    'maxFindings must be between ' . ConfigurationLimits::MAX_FINDINGS_MIN . ' and '
                        . ConfigurationLimits::MAX_FINDINGS_MAX,
                ),
                'maxReportBytes' => Expect::int()->assert(
                    static fn (mixed $value): bool => is_int($value)
                        && $value >= ConfigurationLimits::MAX_REPORT_BYTES_MIN
                        && $value <= ConfigurationLimits::MAX_REPORT_BYTES_MAX,
                    'maxReportBytes must be between ' . ConfigurationLimits::MAX_REPORT_BYTES_MIN . ' and '
                        . ConfigurationLimits::MAX_REPORT_BYTES_MAX,
                ),
                'maxDiagnostics' => Expect::int()->assert(
                    static fn (mixed $value): bool => is_int($value)
                        && $value >= ConfigurationLimits::MAX_DIAGNOSTICS_MIN
                        && $value <= ConfigurationLimits::MAX_DIAGNOSTICS_MAX,
                    'maxDiagnostics must be between ' . ConfigurationLimits::MAX_DIAGNOSTICS_MIN . ' and '
                        . ConfigurationLimits::MAX_DIAGNOSTICS_MAX,
                ),
                'maxRecorderEvents' => Expect::int()->assert(
                    static fn (mixed $value): bool => is_int($value)
                        && $value >= ConfigurationLimits::MAX_RECORDER_EVENTS_MIN
                        && $value <= ConfigurationLimits::MAX_RECORDER_EVENTS_MAX,
                    'maxRecorderEvents must be between ' . ConfigurationLimits::MAX_RECORDER_EVENTS_MIN . ' and '
                        . ConfigurationLimits::MAX_RECORDER_EVENTS_MAX,
                ),
            ])->before($rejectNullSection),
            self::FIELD_VERIFICATION => Expect::structure(['syntax' => Expect::bool()])->before($rejectNullSection),
            self::FIELD_SEMCONV => Expect::structure([
                'enabled' => Expect::bool(),
                'path' => Expect::string()->nullable()->assert(
                    static fn (mixed $value): bool => $value === null
                        || (is_string($value) && $value !== ''
                            && strlen($value) <= ConfigurationLimits::PATH_MAX_BYTES),
                    'semconv path must contain between 1 and ' . ConfigurationLimits::PATH_MAX_BYTES . ' bytes',
                )->assert(
                    static fn (mixed $value): bool => $value === null
                        || (is_string($value) && preg_match('/[\x00-\x1f\x7f]/', $value) !== 1),
                    'semconv path must not contain control characters',
                )->assert(
                    static fn (mixed $value): bool => $value === null
                        || (is_string($value) && !str_contains($value, '://')),
                    'semconv path must not contain ://',
                ),
            ])->before($rejectNullSection),
        ]);

        return new NativeConfigurationSchema(
            $schema,
            new Processor(),
            new ValidationResultFactory(),
        );
    }

    private static function validAffix(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= 128 && preg_match('/^[A-Za-z0-9_]*$/D', $value) === 1;
    }

    /** @param array<mixed> $values */
    private static function validDictionaryKeys(array $values): bool
    {
        foreach (array_keys($values) as $key) {
            if (!is_string($key) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key) !== 1) {
                return false;
            }
        }
        return true;
    }
}
