# CLI Phase 0: Decisions And Evidence

Status: Phase 0 planning review completed 2026-11-28; initial inventory used checkout
`566c43f5`. This records evidence and implementation tasks, not a claim that the CLI
exists or that implementation/release tests pass. See [CLI_PLAN.md](CLI_PLAN.md) for the product contract and
[CLI_TODOS.md](CLI_TODOS.md) for gates. Revalidate these observations against the
checkout and dependencies used for implementation.

**Later decision:** The Phase 0 race-safe platform-mechanism requirement is superseded
by the trusted development-checkout model in [CLI_PLAN.md](CLI_PLAN.md#development-tool-trust-model).
The probes below remain historical evidence of what pathname checks do and do not
guarantee; they do not make a native race-proof adapter a Phase 2 prerequisite.
The earlier directory-exclusion defaults below are also superseded: discovery must not
exclude directories by name, and must honor explicit exclusions and the registry rule.
The earlier duplicate-key rejection requirement is superseded as well. Configuration
uses PHP's JSON decoding behavior, where the last duplicate object key wins, followed by
JSON Schema validation. The decoder does not maintain a separate JSON parser.

## Confirmed Direction

- Package: `it-pack/disenchant-it-command`, in `src/DisenchantItCommand` at the
  monorepo root. Application executable: `disenchant`. The maintainer confirmed the
  suggestions in the plan on 2026-11-28. The approved namespace is
  `ItPack\DisenchantItCommand`.
- Commands: `detect`, `check`, `fix`, `config:validate`, and `config:explain`.
  The plan's illustrated option names are the intended starting point; complete option
  metadata and the machine-result fields still require design and compatibility tests.
- Initial process contract: `0` success/clean or successful fix, `1` proposed changes for
  check/dry-run, `2` invalid usage/configuration, `3` processing/verification/IO
  failure, and `130` interruption where supported. Errors take precedence over changes;
  findings alone do not make successful detection fail.
- One independently installable command package may require Symfony Console directly.
  Standalone handlers must still be usable without constructing a Symfony application.
  Provide normal Composer publication and verify installation without monorepo path
  repositories before release; publication configuration remains implementation work.
- CommandIt owns generic command and projection functionality. Prefer a thin
  package-owned Symfony projection if the generic bridge cannot satisfy the contract;
  both interfaces dispatch the same bus and handlers. Do not duplicate domain logic.
- Use ConfigureIt with `defaults < file < allowlisted environment < explicitly
  supplied CLI` layers. Default list policy is replacement; define exceptions per field.
  Use non-executable bounded JSON by default, with deterministic discovery and strict
  validation. Executable PHP configuration and includes are disabled by default.
- RunIt observation is optional and composed outside DisenchantIt core; integrate
  ConfigureItRunit specifically around configuration resolution. Publication is
  best-effort and must not alter business results or mask business exceptions. No
  DeriveIt dependency is needed.
- Linux is actively supported. PHP support is determined by the actual dependency
  graph; this probe establishes PHP 8.5 only, not PHP 8.6 or other platforms.
- SemConv multi-file fixes are in initial scope. Compute and validate all outputs
  before writing, use guarded per-file replacement, and report known partial writes.
  Cross-file atomicity, rollback and journaling are not promised.
- Reports default to redacted text and versioned JSON; source detail needs opt-in.
  Namespace filtering is unavailable, and SARIF and diff views are deferred.

The maintainer approved the documented Phase 0 decisions on 2026-11-28. Details not
yet specified, including exact public signatures, complete schema fields, diagnostic
codes and all exit-precedence edge cases, still need design and verification. Approval
does not mean the CLI or a stable schema has been implemented.

## Approved Initial Design

The maintainer approved the following initial design and security defaults on 2026-11-28.
They are not implemented or benchmarked; validate them against tests and measurements
rather than treating the numbers as proven safe bounds. Material changes require review.

| Area                | Proposed starting point                                                                                                                                                                                                                                                                                         |
|---------------------|-----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| Namespace           | `ItPack\DisenchantItCommand\`, matching the package directory and sibling conventions.                                                                                                                                                                                                                          |
| Config format       | JSON schema version `1`; reject unknown keys and unsupported versions rather than silently migrating. Lists replace lower layers. Maximum 256 KiB and nesting depth 32.                                                                                                                                         |
| Config discovery    | Look for `disenchant.json` in the invocation directory only; an explicit `--config` selects exactly that file and an unreadable or missing explicit file is an error. No ancestor search.                                                                                                                       |
| Paths               | Default `src`; regular `.php` files only, no symlink following. Exclude dependencies, generated output, `var/**` and the registry. Reject explicitly excluded files, missing/unreadable paths and empty matches. Sort and deduplicate canonical paths; fail on ambiguous root-relative mapping.                 |
| Input budget        | At most 10,000 files, 1,000,000 bytes per source and 100 MiB total input, including registry input. Reconcile the per-file bound with the actual SDK composition.                                                                                                                                               |
| Plan budget         | At most 2,000,000 bytes per output and 200 MiB total proposed output, including registry output and retained plan data. Bounds must also address parser and recorder allocations; byte limits alone do not prove bounded memory.                                                                                |
| Reports             | At most 10,000 findings, 1,000 diagnostics and 10 MiB serialized output. Breaches produce explicit incomplete/failure status, never a clean result. Default to redacted details.                                                                                                                                |
| Syntax verification | Opt-in; separate `php -l` process per output, 10-second timeout and 64 KiB combined captured output, with private temporary files and cleanup. Timeout or output overflow prevents writes.                                                                                                                      |
| Result              | Separate integer config and result schema versions initially `1`; include command, status, completeness, counts, findings, diagnostics, verification and application/partial-write state. Missing locations remain absent or null. Exact fields and codes require review.                                       |
| QA                  | Use the shared `tools/qa` templates as described in the plan. Measure mutation and coverage baselines before selecting nonzero thresholds; make the complete quality gate blocking on a normally resolved supported PHP lane. A split checkout needs dev QA helpers without a runtime monorepo-path dependency. |

Make limits configurable within validated finite ranges; do not silently interpret zero
as unlimited. The precise allowed ranges, precedence of interruption versus other
errors, stream behavior and migration policy must be designed and tested. These
decisions do not change the source-text safety rule or define unspecified API signatures.

## Integration Design

The following design specifies the approved direction for implementation; it is not an
existing API or evidence that the proposed bus, package or optional bridge works.

### CommandIt And Symfony

Use a thin DisenchantIt-owned Symfony projection initially: the current CommandIt
bridge cannot express the required inputs or exits. Register each definition and
handler once with CommandIt; both programmatic invocation and the projection dispatch
the same bus. The projection owns argv conversion, output rendering, safe diagnostics
and process exits, not domain decisions. Keep projection metadata in one mapping keyed
by command and input name; test it against the definitions to detect drift.

Translate only explicitly supplied arguments and options into the CLI configuration
layer, including explicit `false`; do not insert Symfony or CommandIt defaults into
that layer. Retain list presence independently of list contents. Reject invalid scalar
values and conflicting flags with a shared strict request validator for both entry
points; the generic CommandIt coercer is not a substitute for schema validation. Use
Symfony array arguments, repeatable options and negatable booleans where supported;
do not use CommandIt's raw argv parser as the application.

Handlers return a package-owned typed result in the CommandIt result payload. The
projection maps that result rather than treating CommandIt's binary status as the
process status. CommandIt's executor lifecycle on a returned result is not necessarily
the same as the CLI result category: test it and do not use telemetry as the result.
Catch and safely report parsing, validation, dispatch, serialization and output failures
at the boundary without printing raw exception messages by default.

P0-03 tracks additive upstream metadata and projection seams for arity, repetition,
negation, aliases, variadic positionals, rendering and exit mapping, plus raw-parser
arity and repetition fixes. Avoid adding mandatory methods to existing public
interfaces; document parser behavior changes and migration even if signatures remain
unchanged. Replace the thin projection only after upstream parity is demonstrated.
Acceptance: real-bus/programmatic parity, repeatable and absent/false inputs, `--`
paths, invalid input, all exits, safe streams and existing CommandIt regressions.

### SDK Composition And Planning

P0-04 tracks an additive SDK composition entry point or focused factory/configuration
port that preserves existing factory signatures and defaults. It must pass a consistent
scope through detection and filtering, apply naming policy/dictionary consistently to
detection and promotion, and expose supported target and SemConv configuration only
after tests prove it. Existing default target order and opt-in FQCN behavior remain
unchanged for existing consumers. Do not add methods to existing public interfaces just
to serve the CLI; review any observable behavior changes and migration separately.

The planner uses a no-store composition with no-op or demonstrably bounded recording
and no SDK lint observer. It invokes the normal in-memory rewrite, not the SDK's
record-only dry-run, and threads SemConv output through files in sorted order. Compare
original and final bytes, validate all outputs before writes, and use that same plan
for check, dry-run and fix. Registry content that cannot be shown to be safely retained
must be rejected rather than silently regenerated. P0-05 tracks malformed registry,
missing-anchor, promotion and heredoc-zero investigations before unattended fixes.

Acceptance: default factory parity; configured scope and naming parity; promotion and
raw-token combinations; no-store planning; source and registry byte parity; malformed
registry rejection or proven preservation; no target-tree writes on preview; race and
partial-write failure tests; and second-run idempotency.

### Optional Execution Composition

Keep the baseline command package independently installable without RunIt. At the
application composition boundary, install and wire a separate optional integration
module/package only when its RunIt and ConfigureItRunit dependencies are present;
the exact Composer mechanism and compatible versions must be demonstrated by clean
installs. Do not conditionally import RunIt from DisenchantIt core or make external
telemetry authoritative. Phase 1 supplies optional recorder seams; Phase 6 verifies
the functioning whole-command execution and configuration-resolution bridge.

Inside the supported ConfigureItRunit callback build the resolver with the supplied
reporter. A whole-command execution and parent/child relationship require supported
RunIt APIs and independent tests; the configuration bridge alone does not establish
either. Restore context in `finally`, bound retained artifacts, preserve the original
business failure and result, and route optional publication errors through configured
health/fallback reporting without re-entry. P0-06 tracks the measurement-policy test
mismatch and P0-08 tracks actual-version and clean-install verification. Delivery of
measurements is not a prerequisite for command correctness; do not bypass classification.

## Contract Design And Test Obligations

These are planning-level design points, not tested behavior or complete frozen schemas.
The approved defaults and budgets above remain authoritative; exact environment names,
option aliases, field-specific limits and final diagnostic codes must be established in
the implementation's contract review rather than silently invented here.

- Configuration is a bounded non-executable JSON object with schema version 1; unknown
  keys and unsupported versions fail. Each layer retains presence and origin, objects
  merge by documented leaf and lists replace. CLI paths replace configured paths only
  when supplied; file-relative paths use the file directory and CLI paths the invocation
  directory. Document strict environment parsing and its path base before exposing it.
- Config validation/explanation must not discover source. Explanation includes
  provenance and visibly redacted values; no untrusted source, config payload or entire
  environment is printed in default diagnostics. Validate before source reads/writes.
- Root containment must use canonical path components, not string prefix matching;
  reject path escapes, symlinks, explicit excluded/non-PHP files and ambiguous mappings.
  Keep the registry within allowed boundaries and out of input discovery. Exact root
  selection and practical path handling require implementation/security tests; see the
  later trust-model decision above for the limits of the guarantee.
- The versioned result distinguishes success, changes, invalid input, processing
  failure and interruption, with completeness, observed counts, bounded findings,
  diagnostics, verification and application/partial-write state. Missing metadata is
  absent or null rather than invented. JSON stdout and diagnostics stderr are separate;
  output failure cannot be reported as success.
- Exit categories are 0/1/2/3/130 as approved. Processing, verification, IO or reporting
  errors take precedence over changes. Interruption versus a simultaneous independent
  failure remains an explicit edge case to specify and test; forced termination or a
  broken pipe may prevent controlled reporting.
- Required implementation tests include each layer precedence pair and falsy presence,
  actual argv/bus parity, schema and diagnostic codes, boundary and one-over limit
  cases, path traversal/symlink and registry collisions, partial writes, report redaction,
  subprocess timeouts, output errors, and optional telemetry failure injection. Record
  measured memory separately: byte limits alone do not bound all allocations.

The published dependency solve was reviewed as evidence of one PHP 8.5 consumer graph,
not proof of the future CLI package, optional packaging, PHP 8.6 or every allowed version.
Repeat the solve and verify clean consumers and supported lanes during implementation.

### Draft V1 Command Contract

The following fills in candidate names and edge cases for P0-01/P0-02. It is a design
draft, not an implemented interface or an extension of the maintainer's earlier
approval to previously unspecified details. Review it before stabilizing public APIs.

| Command | Inputs and options | Outcome |
|---|---|---|
| `detect [paths...]` | Common config/reporting and supported scope options | Findings alone do not fail the command. |
| `check [paths...]` | Common options and supported rewrite, registry and verification options | Computes final proposed output without target-tree writes. |
| `fix [paths...]` | Same planning options as check; `--dry-run` | Applies a validated shared plan; dry-run has check semantics. |
| `config:validate` | Config and reporting options | Validates resolved configuration without source discovery. |
| `config:explain` | Config and reporting options | Reports redacted effective values and provenance without source discovery. |

Candidate common options are `--config=FILE`, `--format=text|json`, `--verbose`,
`--include-source-details`, `--help` and `--version`. A sensitive-detail opt-in warns
on stderr; verbosity alone never enables source details. Help and version do not load
configuration. For applicable scan commands, use repeatable `--exclude=GLOB` and
positional paths, with `--` for paths beginning with `-`. Candidate rewrite options
are `--min-occurrences=N`, `--fqcn`/`--no-fqcn`, `--semconv`/`--no-semconv`,
`--semconv-path=FILE` and `--verify-syntax`/`--no-verify-syntax`. Reject unsupported
options, repeated scalar values and conflicting boolean forms. Repeatable CLI lists
replace the corresponding lower-priority list when supplied. Do not expose scope,
naming or promotion controls until the SDK composition supports them; namespace filters
remain unsupported. The SDK rewrite threshold currently defaults to 1; do not infer a
different CLI default from the plan's illustrative configuration.

Candidate configuration fields are `version`, `paths`, `exclude`, `minOccurrences`,
`promotion.fqcn`, `output.format`, `output.includeSourceDetails`,
`verification.syntax`, `semconv.enabled`, `semconv.path` and a `limits` object for the
approved finite budgets. Default config discovery may yield no file, in which case
defaults apply; a missing or unreadable explicitly selected file fails. Reject malformed
JSON, invalid encoding, duplicate object keys, unknown keys, wrong types and unsupported
versions. A supplied file must declare integer version 1. Avoid implicit type coercion.
Per-field ranges and the exact environment allowlist must be published with the actual
schema; no unimplemented configuration key may be silently accepted. Built-in safety
exclusions and registry exclusion cannot be disabled by replacing the user exclude list.

Candidate result v1 fields are `version`, `command`, `status`, `complete`, `counts`,
`findings`, `changes`, `diagnostics`, `verification` and `application`. Counts describe
observed work and are partial when `complete` is false. Findings carry only available,
safe metadata; change entries identify destination and kind, not source bytes. The
application record distinguishes not attempted, complete, partial and uncertain
outcomes, including known applied and unapplied destinations. A result cap must reserve
space for an incomplete/error indication where possible; a stream failure may prevent a
valid final JSON document. Default output contains no literal values, source snippets or
absolute paths. Config explanation includes redacted effective values and origins.

Candidate stable diagnostic codes are `DIC_USAGE_INVALID`, `DIC_CONFIG_READ`,
`DIC_CONFIG_INVALID`, `DIC_PATH_INVALID`, `DIC_DISCOVERY_EMPTY`, `DIC_INPUT_LIMIT`,
`DIC_PARSE_FAILED`, `DIC_PLAN_FAILED`, `DIC_PLAN_LIMIT`, `DIC_VERIFY_FAILED`,
`DIC_CONCURRENT_CHANGE`, `DIC_APPLY_FAILED`, `DIC_REPORT_LIMIT`, `DIC_OUTPUT_FAILED`,
`DIC_INTERRUPTED` and `DIC_INTERNAL`. Their messages must be safe and their meanings
versioned independently of localized text. Codes and exact result fields need contract
review and tests before being advertised as stable.

Candidate precedence for simultaneously observed conditions is: processing, verification,
IO or output failure `3`; otherwise interruption `130`; otherwise invalid usage/config
`2`; otherwise changes in check/dry-run `1`; otherwise success `0`. This extends the
approved error-over-changes rule and still needs review, especially for interruption
during a failed write. Forced termination or a broken pipe can prevent controlled output
and exit mapping. Never infer an unobserved later failure.

Required acceptance cases are absent versus explicit falsy values; every precedence
pair and mixed-origin path; duplicate/unknown/oversized config; invalid options and
`--` paths; each exit and combined failure; valid bounded machine output and stream
errors; exact-limit and one-over budgets; no-store preview/fix parity; symlink and
traversal defenses; partial-write reporting; and telemetry failure isolation. Implement
these in the later package phases; the draft itself does not constitute a passing test.

## SDK Feature Matrix

The evidence column names representative code and tests. Presence of a test file is
not a claim that all combinations have been tested. Owners refer to the responsible
package or future CLI implementation, not assigned individuals.

Matrix disposition: source, findings, grouping, preview and verification are evidenced
by the cited implementation, with CLI parity tracked in P0-01/P0-08 and later phase
tests. Filtering, scope, heredoc limits, promotion, naming, rewrite and SemConv gaps
map to P0-04/P0-05; bounded reporting and execution recording map to P0-01/P0-06.
Namespace filtering, SARIF findings and diff views are explicitly unsupported/deferred.
The cited behavior has not been established for every version or combination.

| Capability             | Current checkout and default                                                                                                                                                                                                                                    | CLI treatment and remaining work                                                                                                                                                                                   | Evidence                                                                                                                                                                         |
|------------------------|-----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| Source interface       | One source string and optional relative path; detection, rewrite and SemConv rewrite are separate operations. No project walker.                                                                                                                                | CLI owns discovery, IO and cross-file orchestration; never execute or autoload analysed source.                                                                                                                    | `src/Contract/DisenchanterInterface.php`; `src/Adapter/Detection/Detector.php`                                                                                                   |
| Findings               | String and numeric literal values, raw tokens, line ranges, role and naming context are collected; no column in the literal contract. Class constant declarations are excluded.                                                                                 | Preserve SDK classifications, protect literal values, and do not invent column precision. Test `NumericDetectionTest.php` and `MagicLiteralVisitorTest.php` cases end-to-end.                                      | `src/Adapter/Detection/MagicLiteralVisitor.php`; `src/ValueObject/Literal/LiteralInterface.php`                                                                                  |
| Filtering              | Identifier-like strings generally qualify; exception messages, formats and enum backing values are excluded; SQL/JSON have separate acceptance paths. Numbers need naming hints and trivial values are excluded.                                                | CLI must not reclassify; SDK owner should add targeted tests for exclusions interacting with subkinds and FQCN.                                                                                                    | `src/Adapter/Grouping/CandidateFilter.php`; `tests/Unit/CandidateFilterTest.php`                                                                                                 |
| Grouping and threshold | Numeric groups incorporate naming context. Rewrite defaults to `minOccurrences=1`; detection finds candidates, not necessarily final changes.                                                                                                                   | Validate the CLI threshold; compare final bytes, not candidate counts, to determine changes. Do not key numeric findings solely by value.                                                                          | `src/Core/Disenchanter.php`; `src/Factory/DetectorFactory.php`                                                                                                                   |
| Scope                  | Default detector uses `DisenchantScope::default()`, which ignores `tests/**`, `fixtures/**` and `var/**`; direct constructor defaults differ. Path/value filters exist; namespace fields are ignored.                                                           | Pass stable relative paths. SDK owner: expose supported scope via reviewed composition; reject namespace options until implemented and tested.                                                                     | `src/ValueObject/Scope/DisenchantScope.php`; `src/Adapter/Detection/ScopeFilter.php`; `tests/Unit/Adapter/ScopeFilterTest.php`                                                   |
| Heredoc and limits     | Default heredoc size is 4,096; detector's default source ceiling is 1,000,000 bytes and cache holds 32 entries. Detection is not incremental parsing. Documentation says heredoc limit zero is unlimited, but visitor comparison skips nonempty bodies at zero. | SDK owner: resolve zero-limit discrepancy with tests. CLI owner: reconcile configurable per-file/total limits with SDK limits and avoid streaming claims.                                                          | `src/ValueObject/Scope/DisenchantScopeInterface.php`; `src/Adapter/Detection/MagicLiteralVisitor.php`; `src/Adapter/Detection/Detector.php`                                      |
| Promotion              | Default target order is flag set, backed enum, class constant; optional FQCN conversion is first when enabled. Independent target toggles are not exposed by the top-level factory.                                                                             | Test targets separately and in combination, including raw numeric tokens, valid identifiers, float closed sets and enum runtime semantics. Report only actual selected actions. SDK owner resolves failures found. | `src/Factory/PromotionTargetFactory.php`; `src/Adapter/Rewriting/BackedEnumTarget.php`; `src/Adapter/Rewriting/FlagSetTarget.php`; `tests/Unit/Adapter/BackedEnumTargetTest.php` |
| Naming                 | Factory accepts policy and dictionary, but detection uses a separately constructed default resolver. Dictionary JSON silently ignores non-string entries.                                                                                                       | Validate dictionary input strictly; SDK owner: test displayed candidate names against promoted names under configured policy/dictionary and address discrepancies.                                                 | `src/Factory/DisenchanterFactory.php`; `src/Adapter/Naming/DictionaryNameResolver.php`                                                                                           |
| Preview                | `rewrite(..., dryRun: true)` records a plan but returns original source; `rewriteWithSemConv()` has no dry-run flag.                                                                                                                                            | Calculate proposed final bytes with a non-writing composition; recorder events and candidate counts are not a final diff. Test check/fix parity.                                                                   | `src/Core/Disenchanter.php`; `tests/Unit/DisenchanterDryRunTest.php`                                                                                                             |
| Rewrite                | Line-based rewriting skips some missing anchors and has special multiline handling; test presence does not establish all-edits-applied semantics.                                                                                                               | SDK/CLI owners: test missing anchors, same-line occurrences, collisions, newlines and malformed output before unattended fixes; detect failures rather than silently claim success.                                | `src/Adapter/Rewriting/LineBasedRewriter.php`; `tests/Unit/LineBasedRewriterTest.php`                                                                                            |
| SemConv                | Default `Generated\SemConv` / `SemConv.php`; collector merges generated-format entries and rejects differing values, but regenerates registry content. An injected store saves during collection, even when existing source is supplied.                        | Use no store or a proven non-writing store for planning. Validate registry preservation and malformed input; stage and commit outputs separately. Enum and flag-set artifacts do not supply registry placements. | `src/Adapter/SemConv/SemConvCollector.php`; `src/Adapter/SemConv/FileSemConvStore.php`; `src/Adapter/Rewriting/FlagSetTarget.php`; `tests/Unit/Phase5SemConvStoreTest.php` |
| Verification           | Optional SDK observer runs `php -l` on source, not the generated registry; dry-run skips it.                                                                                                                                                                    | CLI owner: verify every proposed output in a separate bounded subprocess with timeout, private temporary files and cleanup; syntax is not semantic correctness.                                                    | `src/Adapter/Reporting/PhpLintObserver.php`; `src/Core/Disenchanter.php`                                                                                                         |
| Recording              | No-op recorder by default; JSON and SARIF recorders retain artifacts in arrays. SARIF is not a location-rich findings report.                                                                                                                                   | CLI owner: separate bounded, redacted result model from artifacts; do not advertise bounded SARIF or delivery guarantees.                                                                                          | `src/Adapter/Reporting/JsonReportRecorder.php`; `src/Adapter/Reporting/SarifRecorder.php`                                                                                        |

## Documentation Drift And Follow-Up

- SDK `composer.json` requires PHP `^8.5`; `README.md` and `docs/USER_GUIDE.md`
  contain older PHP 8.4 statements. SDK owner: correct separately with review.
- README/guide describe backed enums as future or unavailable, while the default
  promotion factory includes a backed-enum target. Existing enum backing values are
  excluded from detection, which is a different concern. SDK owner: reconcile prose.
- `DisenchantScopeInterface` documents zero heredoc limit as unlimited but visitor
  behavior differs. SDK owner: decide intended contract and add regression coverage.
- `LiteralInterface` describes subkind as recognition-only, while filtering/target
  code uses subkind. `SarifRecorder` describes bounded output but retains an array.
  SDK owner: review and correct claims or implementation as appropriate.
- The Disenchanter interface describes pure transformations while an injected
  SemConv store can persist. SDK owner: clarify the side-effect contract; CLI planning
  must not use the filesystem store regardless of documentation changes.

These are identified tasks, not evidence that the corresponding fixes have been implemented.

## CommandIt And Symfony Prototype

Environment: PHP `8.5.13`, installed Symfony Console `8.2.0`. The CommandIt manifest
suggests Symfony rather than requiring it. The following existing tests passed from
`src/CommandIt`:

```sh
vendor/bin/codecept run Unit Adapter/CLI/ConsoleCommandTest.php --no-colors --no-artifacts
vendor/bin/codecept run Unit Adapter/CLI/ArgvInputParserTest.php --no-colors --no-artifacts
```

Results: respectively 9 tests / 18 assertions and 12 tests / 19 assertions. Passing
existing tests does not imply compatibility with the desired command contract.

| Probe                  | Observed behavior                                                                                                                                                                             | Required work                                                                                                       |
|------------------------|-----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|---------------------------------------------------------------------------------------------------------------------|
| Typed result and exits | Bridge renders payload; success maps to 0 and other returned statuses or bus exceptions to 1. An object payload without serializer failed.                                                    | Generic CommandIt result rendering/exit extension or thin CLI-owned mapper; test every category and output failure. |
| Repeated options       | `--include=a --include=b` delivered only `b`; bridge does not project `VALUE_IS_ARRAY`.                                                                                                       | Generic repeatable option metadata and projection, with list-presence semantics.                                    |
| Boolean presence       | Symfony bridge parsed `--force src`, but rejected `--no-force` and drops false values before resolution.                                                                                      | Negatable flags and explicit presence; don't insert default values into the CLI layer.                              |
| Aliases and paths      | `-f` rejected; one positional supported; `--force -- -src` accepted a leading-dash path, second positional rejected.                                                                          | Generic aliases and variadic positional projection; subprocess tests of `--`.                                       |
| Errors and streams     | Raw thrown message was sent to stderr with `ConsoleOutput`; failed result payload went to stdout; without error stream the bridge falls back to output. Coercion precedes dispatch try/catch. | Safe diagnostics, structured result/diagnostic stream policy, and explicit fallback/error mapping.                  |
| Raw parser             | `--force src` consumed `src` as the boolean value and then reported missing path; repeated options overwrote earlier values. `--force -- -src` succeeded.                                     | CommandIt owner: fix arity and define repetition/terminator semantics. Do not use it as the CLI application.        |

An in-memory Symfony-only projection using `InputArgument::IS_ARRAY`,
`VALUE_REQUIRED | VALUE_IS_ARRAY`, and `VALUE_NEGATABLE` correctly distinguished
absent/true/false, accepted repeated options, multiple paths and a leading-dash path
after `--`, and returned a custom exit code. It did not dispatch the CommandIt bus,
prove list-presence semantics, or exercise a real installed CLI. Generic upstream
changes require their normal compatibility review; the thin package projection remains
the fallback, not an authorization to silently alter public CommandIt interfaces.

## ConfigureIt And RunIt Prototype

Four JSON-backed layers registered in shuffled order at priorities 10/20/30/40 yielded
the intended defaults/file/environment/CLI precedence and winning-layer provenance.
Explicit `false`, `0`, `""`, `[]`, and `null` were present and won; absent keys
remained absent. The tested empty list replaced a lower list; nested lower-priority
siblings survived. Registering layers caused a flat `addSource()` key to be ignored,
consistent with `../ConfigureIt/src/Core/ConfigurationBuilder.php`. The same probe
worked with the checkout and released ConfigureIt `1.1.1`. It did not test actual
environment parsing, Symfony presence, full schema validation or all structural
conflicts. Add those tests in Phase 2.

The supported bridge shape is:

```php
ConfigureItExecutions::run(
    $runtime,
    $name,
    fn (ResolutionReporterInterface $reporter) => $builder->build($reporter)->resolve(),
);
```

The bridge source example suggesting `resolve($reporter)` conflicts with the current
resolver API and produced a `TypeError` in the probe. ConfigureItRunit owner: correct
the example separately. A released-graph probe resolved configuration and preserved
the identical thrown exception; it did not prove command/configuration parent-child
relationships or context isolation. Its reporter retains occurrence/observation arrays
and opens synthetic stage occurrences; boundedness and measured scopes are unproven.

The existing ConfigureItRunit suite run below produced **6 tests, 58 assertions, 2
failures**: expected `files_loaded` and `validation_errors` measurements were absent.
A separate default-policy RunIt probe reported four dropped-measurement health notices.
Source inspection of the current checkout explains the mismatch: the reporter emits
measurements, but RunIt's `DefaultMeasurementClassifier` drops them before publication,
including with a null redactor or a custom publisher-stack factory. The bridge tests
expect measurements in the sink. See `../ConfigureItRunit/src/RunItResolutionReporter.php`,
`../RunIt/src/Application/Publication/DefaultMeasurementClassifier.php` and
`../RunIt/tests/Unit/SDK/Builder/MeasurementSecurityTest.php`. Later assertions may
also need review, but additional failures have not been demonstrated. Do not disable
classification to make tests pass. The released-package probe and current checkout are
different evidence; verify the actual resolved release candidate before concluding
their policies are identical.

RunIt's detailed security/compatibility documents report Phase 2 complete while its
README describes it as incomplete. Compatibility guidance requires affected downstream
issues to be fixed and verified before release; it does not establish a blanket release
ban on every downstream package. Reconcile those documents separately. If exported
configuration measurements are required, an approved bounded classification/export
policy is needed; otherwise document that delivery is not guaranteed.

```sh
# Run from src/ConfigureItRunit
vendor/bin/codecept run Unit ConfigureItExecutionsTest --no-colors --no-artifacts
```

## Dependency Evidence

A temporary consumer on PHP `8.5.13` and Composer `2.9.7` solved and installed stable
constraints `php ^8.5`, `it-pack/disenchant-it ^1.1`, `it-pack/command-it ^1.1`,
`it-pack/configure-it ^1.1`, and `symfony/console ^8.0`; adding
`it-pack/configure-it-runit ^1.1` and `it-pack/run-it ^1.1` also solved. Resolved:
DisenchantIt `1.1.1`, CommandIt `1.1.1`, ConfigureIt `1.1.1`, ConfigureItRunit
`1.1.1`, RunIt `1.3.1`, Symfony Console `8.2.0`, nikic/php-parser `5.10.0`, and
OpenTelemetry sem-conv `1.45.1`. `composer check-platform-reqs --no-dev` passed;
Composer reported no advisories during the solve. This is a published-package probe,
not a solve of the unpublished checkout, every permitted version, an optional-install
packaging mechanism, or PHP 8.6. Temporary probes were run under `/tmp/kilo/cli-phase0`.
Repeat the solve for the implemented package and release matrix.

## Command Package Scaffold Review

On 2026-11-28 the committed `../DisenchantItCommand` scaffold at `c54de53f` was
inspected. Its manifest declares the package, PHP `^8.5`, the approved PSR-4 mapping,
the `just-bases/*` development baseline and initial QA script names. It currently has
no CLI runtime dependencies beyond PHP, no executable or command implementation, and
no tracked tests. Therefore the previous published-sibling dependency probe is not a
solve of this package's intended dependency graph.

With the existing local PHP 8.5.13/Composer 2.9.7 installation, Composer validation
passed. Style passed on five configuration files; architecture passed with zero
classes analyzed. Test and unit commands returned success with zero tests, while the
integration command could not find its suite. PHPStan failed because there were no
source files to analyze. The production audit had no production packages to audit;
the full audit reported no advisories and one abandoned package, `doctrine/annotations`.
These results do not establish meaningful QA coverage or a successful package gate.

Follow-up is tracked in Phase 1: reconcile suite discovery and actor setup, PHPStan's
PHP 8.4 target and source-only paths with the PHP 8.5 manifest, add and verify mutation
configuration/tooling and a measured threshold, include mutation in `quality`, and
exercise non-vacuous architecture rules. Verify shared QA helpers in a split checkout,
CI and release registration, and the clean runtime dependency graph. Do not treat the
existing zero-threshold mutation script as a release gate.

## Focused Verification

On 2026-11-28, PHP 8.5.13 and Codeception 5.3.7, the following focused SDK run passed
**65 tests and 152 assertions**. It covers selected scope, numeric, dry-run and SemConv
tests, not CLI behavior, the heredoc-zero discrepancy or complete preview/fix parity:

```sh
# From src/DisenchantIt; output redirected outside the worktree
vendor/bin/codecept run unit --filter 'DisenchanterScopeTest|DisenchantScopeTest|ScopeFilterTest|NumericDetectionTest|NumericNameGeneratorTest|TypedNumericRewriteTest|DisenchanterDryRunTest|Phase5SemConvStoreTest|FileSemConvStoreTest|SemConvAliasRewriterTest|DisenchanterTest|MagicLiteralVisitorTest' --override 'paths: output: /tmp/kilo' --no-rebuild --no-colors
```

ConfigureIt's `Core/LayerOrderTest` passed 4 tests/6 assertions,
`Core/ValidationProcessorTest` passed 4 tests/5 assertions, and integration
`Core/ConfigurationResolverTest` passed 5 tests/11 assertions. These focused runs do
not establish CLI environment parsing, option presence or filesystem policy.
ConfigureItRunit's `ConfigureItExecutionsTest` again failed 2 of 6 tests/58 assertions
on the missing `files_loaded` and `validation_errors` measurements described above;
later assertions in those tests were not reached. Runs disabled actor rebuilding and
the `RunFailed` event handler in memory to avoid test artifacts in the worktree.

## Cross-Package Work Register

These local planning entries track proposed work; they are not external issues, assigned
owners, approved signatures or claims of completed implementation. Link actual reviews
and issues when available. Package names indicate the likely owning boundary.

For this plan, the checked-in P0 register and the phase checklists are the local task
tracker: the maintainer approved the documented directions, and each entry records an
owning boundary and acceptance work. No external issue or individual assignment is
implied. P0-03's generic upstream improvements are tracked separately from the initial
thin projection; the latter must not wait for optional upstream ergonomics. P0-04/P0-05
are prerequisites for exposing the affected SDK controls and safe unattended fixes.
P0-06 is an affected-integration release verification obligation, not a reason to
bypass security policy. P0-07 is separately reviewed documentation work. P0-08 is
implementation/release evidence, not a claim that the current package graph is solved.

| ID    | Boundary                            | Work and acceptance evidence                                                                                                                                                                                                                                                   |
|-------|-------------------------------------|--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| P0-01 | CLI                                 | Review namespace, versioned config/result fields, option names, diagnostic codes, process precedence and the finite defaults above. Include redaction, invalid-version and incomplete-result cases.                                                                            |
| P0-02 | CLI                                 | Review discovery, explicit exclusions, empty matches, root ambiguity, symlink races, registry boundaries and partial-write ordering against security requirements.                                                                                                             |
| P0-03 | CommandIt / CLI                     | Review generic repeatable/negatable options, aliases, variadic paths, typed result rendering, streams and exit mapping; document compatibility and choose approved upstream changes or a thin package-owned projection. Exercise real argv and bus parity.                     |
| P0-04 | DisenchantIt SDK                    | Propose composition for supported scope and other missing controls, with factory parity, naming/dictionary and promotion tests; reject namespace filtering until separately implemented. Review any public interface compatibility.                                            |
| P0-05 | DisenchantIt SDK                    | Investigate heredoc zero-limit contract, rewrite missing anchors, promotion edge cases and SemConv registry preservation/store effects. Add regression tests and document contract decisions before unattended fixes.                                                          |
| P0-06 | ConfigureItRunit / RunIt            | Separate bridge mapping tests from secure publication tests, assess all resulting failures and verify health reporting. Decide whether delivered measurements are required; if so review a safe bounded policy, never bypass classification. Validate actual release versions. |
| P0-07 | SDK / ConfigureItRunit / RunIt docs | Separately review and correct PHP and enum drift, subkind/recorder and SemConv side-effect claims, bridge callback example, and conflicting RunIt security-status documentation.                                                                                               |
| P0-08 | CLI / release                       | Re-solve the implemented package and optional integration, verify a clean consumer and split-checkout QA, and run supported PHP/Linux, security, quality and downstream compatibility gates.                                                                                   |

### Capability Disposition

This review maps each inventoried capability to its owning boundary and follow-up;
the source citations and scope of the evidence remain in the SDK feature matrix above.

| Capability | Disposition / owner / acceptance tracking |
|---|---|
| Single-source API and source safety | Current source interface inspected; CLI discovery and no-execution tests: CLI P0-01/P0-08, phases 2–6. |
| Literal locations, roles and grouping | Current visitor/filter inspected; CLI must not invent missing columns or selected actions: SDK P0-04, CLI P0-01; phase 3 parity tests. |
| Role/subkind and FQCN filtering | Branch interactions require targeted verification, not a blanket exclusion claim: SDK P0-05; negative tests in phases 3/5. |
| Path/value/test scope | Default scope differs from CLI discovery policy; explicit `tests/**` and `fixtures/**` must not silently appear analyzed if SDK excludes them: SDK P0-04 and CLI P0-02; phases 2/5. Namespace filters are unsupported. |
| Heredoc and source limits | Existing zero-limit discrepancy and detector ceiling: SDK P0-05 and CLI P0-01; boundary tests in phases 2/5. CLI limits cannot imply a larger SDK-supported limit. |
| Constants, backed enums, flag sets and FQCN | Default order inspected; independent toggles and combinations unverified: SDK P0-04/P0-05; target and semantic tests in phases 4/5. |
| Naming and dictionary | Existing factory paths may disagree: SDK P0-04; detect/promote parity and strict dictionary validation in phases 3/5. |
| Preview and rewrite | SDK dry-run returns original bytes; rewrite completeness needs proof: SDK P0-05, CLI P0-01/P0-02; phase 4 golden and failure tests. |
| SemConv merge, alias and store | No-store planning, preservation/rejection, collisions and enum/flag-set exclusion: SDK P0-05 and CLI P0-02; phase 5. Registry FQCN/path and consumer autoload requirements must be documented and tested; syntax alone is insufficient. |
| Syntax verification | SDK observer does not verify every proposed output: CLI P0-01/P0-02; phase 4 isolated, bounded subprocess tests. |
| Findings and chosen actions | The public SDK does not expose all selected actions or skip reasons. Do not infer them from candidate counts or changed bytes; SDK P0-04/P0-05 must define a supported planning/result seam or the report marks them unavailable. |
| Recording and telemetry | Existing recorders can retain unbounded artifacts; optional bridge measurement mismatch: CLI/ConfigureItRunit/RunIt P0-06; phase 6 boundedness, classification and failure isolation. |
| Command projection and configuration | Existing bridges and loaders do not satisfy all CLI semantics: CommandIt/CLI P0-03 and CLI P0-01/P0-02; phases 1/2 contract and negative tests. |
| SARIF, diff and namespace filtering | Explicitly deferred or unsupported, not silently accepted. |

### Security And Input Prototypes

On Linux/PHP 8.5.13, isolated Phase 0 probes against the current ConfigureIt checkout
showed that `JsonLoader` uses associative `json_decode` without CLI schema, byte or
depth limits: duplicate decoded keys resolve to the last value, `{}` and `[]` become
indistinguishable empty arrays, and an oversized document and unknown version were
accepted. Invalid UTF-8 was rejected. PHP decoder nesting semantics require an explicit
definition of the approved 32-level limit. A future strict loader must detect duplicate
decoded keys before information is lost and enforce bounded reads and typed schema.

`FileReader` follows symlinks and reads without a bound; `FileSource` discovered a
symlinked file. A simple canonical string-prefix check allowed a sibling directory
with the same prefix, while leaf-only symlink checks missed a symlinked parent.
Component-aware checks alone do not prove race safety. The original Phase 0 direction
was to require reviewed platform mechanisms or fail closed. The later trust-model
decision supersedes that prerequisite: enforce practical root and no-follow policies,
test detected substitution and concurrent changes, and do not claim race-proof safety.

An allowlisted ConfigureIt `EnvReader` value containing a newline produced an extra key
when passed through `EnvLoader`. The CLI must use a strictly typed direct mapping or
equivalent safe encoding, not blindly compose that reader/loader pair. In the same
probes, shuffled layer precedence and false/zero/list replacement worked, but an empty
object became an empty list and structural conflicts left parent and child provenance.
Validate each layer and preserve object/list identity and winning provenance; do not
render `ConfigurationSnapshot::toArray()` directly because it included absolute resource
URIs and timestamps. These are adapter observations, not tested CLI behavior.

Reproduce the duplicate-key observation from `src/ConfigureIt` with:

```sh
php -r 'require "vendor/autoload.php"; $l=new ItPack\ConfigureIt\Adapter\JsonLoader(); var_export($l->load("{\"a\":1,\"\\u0061\":2}")->toArray());'
```

It returned `array ('a' => 2)`. Add exact/one-over byte and depth tests, decoded-key
duplicates, malformed UTF-8, typed environment values with newline and `=`, path and
symlink attacks, structural conflicts, redaction and provenance to P0-01/P0-02 and
phase 2. No probe establishes race safety or a complete CLI implementation.

### Contract Review Disposition

The draft's exact option and schema names, finite allowed ranges, diagnostic codes,
interruption precedence and optional package mechanism remain provisional until their
implementation contract review; this does not invalidate the approved Phase 0 direction.
In particular, Symfony's scalar parsing overwrites repeated options and conflicting
negations, so the projection must preserve raw occurrence information before validating
those rules. Define an explicit way to clear a configurable list, or state it cannot be
cleared from CLI; built-in safety exclusions remain mandatory. Define registry FQCN,
path base and consumer autoload ownership before advertising alternate registry paths.
P0-01 through P0-05 and phases 1–5 track these decisions and acceptance tests.

## Maintainer Approval Checkpoints

The maintainer approved the documented Phase 0 decisions in this conversation on
2026-11-28. Approval covers the stated direction and defaults, not details that have
not yet been designed. Later implementation and release verification remain separate,
and material changes require renewed review.

- [x] **Security-sensitive defaults:** approve the documented P0-01 and P0-02 proposals
  for configuration trust and discovery, root and symlink boundaries, exclusions,
  filesystem and partial-write behavior, finite resource and report limits, redaction,
  and subprocess verification. Approval: maintainer, 2026-11-28.
- [x] **PHP namespace:** `ItPack\DisenchantItCommand` as the package's PSR-4 namespace
  (P0-01). Approval: maintainer, recorded in the checklist.
- [x] **CommandIt contract direction:** generic improvements belong in CommandIt, with
  a thin package-owned projection where appropriate (P0-03). Approval: maintainer,
  2026-11-28. Define and test the specific signatures and compatibility details.
- [x] **DisenchantIt SDK contract direction:** expose supported composition controls
  through reviewed SDK changes and preserve documented boundaries (P0-04/P0-05).
  Approval: maintainer, 2026-11-28. Specific signatures and tests remain to be designed.
- [x] **RunIt integration direction:** optional observation, best-effort publication
  and no requirement for durable measurement delivery (P0-06). Approval: maintainer,
  2026-11-28. Actual packaging and publication-policy details remain to be specified;
  resolution and verification against release versions remain required.

## Phase 0 Planning Gate

**Passed for planning, 2026-11-28:** the capability dispositions, limited dependency
solve, integration prototypes, maintainer-approved direction and local P0 work register
have been reviewed. Each inventoried area maps to inspected behavior, an explicitly
unsupported capability, or work with an owning boundary and acceptance evidence. The
register is local tracking, not evidence of external issue creation or implementation.

The draft's unspecified public details remain provisional for the named implementation
contract reviews. The ConfigureItRunit measurement mismatch, security-adapter gaps,
real package dependency solve and CLI behavior remain open in their relevant later
phases. Phase 0 closure does not assert these fixes exist or any later gate has passed.
