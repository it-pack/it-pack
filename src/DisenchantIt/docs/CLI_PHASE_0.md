# CLI Phase 0: Decisions And Evidence

Status: inventory and initial prototypes completed on checkout `566c43f5`, 2026-11-28.
This records evidence and implementation tasks, not a claim that the CLI exists or that
the Phase 0 gate has passed. See [CLI_PLAN.md](CLI_PLAN.md) for the product contract and
[CLI_TODOS.md](CLI_TODOS.md) for gates. Revalidate these observations against the
checkout and dependencies used for implementation.

## Confirmed Direction

- Package: `it-pack/disenchant-it-command`, in `src/DisenchantItCommand` at the
  monorepo root. Application executable: `disenchant`. The maintainer confirmed the
  suggestions in the plan on 2026-11-28. The plan does not specify a namespace;
  `ItPack\DisenchantItCommand` is a convention-based candidate, not a confirmed name.
- Commands: `detect`, `check`, `fix`, `config:validate`, and `config:explain`.
  The plan's illustrated option names are the intended starting point; complete option
  metadata and the machine-result fields still require design and compatibility tests.
- Proposed process contract: `0` success/clean or successful fix, `1` proposed changes for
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

The user confirmed the plan's suggestions, not unspecified values. In particular,
exact resource limits, the namespace, complete schema and diagnostic codes, schema
migrations, namespace-filtering work, and the detailed filesystem/discovery policies
remain to be settled and tested. The illustrative JSON's schema version `1` is a
starting point, not evidence of an implemented stable schema.

## Initial Design Proposals

The following concrete working proposals make the outstanding decisions reviewable.
They are not implemented, benchmarked, or approved public/security contracts. Revisit
them with the maintainer before completing Phase 0, and adjust them based on tests and
real resource measurements rather than interpreting the numbers as proven safe bounds.

| Area | Proposed starting point |
|---|---|
| Namespace | `ItPack\DisenchantItCommand\`, matching the package directory and sibling conventions. |
| Config format | JSON schema version `1`; reject unknown keys and unsupported versions rather than silently migrating. Lists replace lower layers. Maximum 256 KiB and nesting depth 32. |
| Config discovery | Look for `disenchant.json` in the invocation directory only; an explicit `--config` selects exactly that file and an unreadable or missing explicit file is an error. No ancestor search. |
| Paths | Default `src`; regular `.php` files only, no symlink following. Exclude dependencies, generated output, `var/**` and the registry. Reject explicitly excluded files, missing/unreadable paths and empty matches. Sort and deduplicate canonical paths; fail on ambiguous root-relative mapping. |
| Input budget | At most 10,000 files, 1,000,000 bytes per source and 100 MiB total input, including registry input. Reconcile the per-file bound with the actual SDK composition. |
| Plan budget | At most 2,000,000 bytes per output and 200 MiB total proposed output, including registry output and retained plan data. Bounds must also address parser and recorder allocations; byte limits alone do not prove bounded memory. |
| Reports | At most 10,000 findings, 1,000 diagnostics and 10 MiB serialized output. Breaches produce explicit incomplete/failure status, never a clean result. Default to redacted details. |
| Syntax verification | Opt-in; separate `php -l` process per output, 10-second timeout and 64 KiB combined captured output, with private temporary files and cleanup. Timeout or output overflow prevents writes. |
| Result | Separate integer config and result schema versions initially `1`; include command, status, completeness, counts, findings, diagnostics, verification and application/partial-write state. Missing locations remain absent or null. Exact fields and codes require review. |
| QA | Use the shared `tools/qa` templates as described in the plan. Measure mutation and coverage baselines before selecting nonzero thresholds; make the complete quality gate blocking on a normally resolved supported PHP lane. A split checkout needs dev QA helpers without a runtime monorepo-path dependency. |

Make limits configurable within validated finite ranges; do not silently interpret zero
as unlimited. The precise allowed ranges, precedence of interruption versus other
errors, stream behavior and migration policy must be reviewed and tested. These
proposals do not change the source-text safety rule or authorize public API changes.

## SDK Feature Matrix

The evidence column names representative code and tests. Presence of a test file is
not a claim that all combinations have been tested. Owners refer to the responsible
package or future CLI implementation, not assigned individuals.

| Capability | Current checkout and default | CLI treatment and remaining work | Evidence |
|---|---|---|---|
| Source interface | One source string and optional relative path; detection, rewrite and SemConv rewrite are separate operations. No project walker. | CLI owns discovery, IO and cross-file orchestration; never execute or autoload analysed source. | `src/Contract/DisenchanterInterface.php`; `src/Adapter/Detection/Detector.php` |
| Findings | String and numeric literal values, raw tokens, line ranges, role and naming context are collected; no column in the literal contract. Class constant declarations are excluded. | Preserve SDK classifications, protect literal values, and do not invent column precision. Test `NumericDetectionTest.php` and `MagicLiteralVisitorTest.php` cases end-to-end. | `src/Adapter/Detection/MagicLiteralVisitor.php`; `src/ValueObject/Literal/LiteralInterface.php` |
| Filtering | Identifier-like strings generally qualify; exception messages, formats and enum backing values are excluded; SQL/JSON have separate acceptance paths. Numbers need naming hints and trivial values are excluded. | CLI must not reclassify; SDK owner should add targeted tests for exclusions interacting with subkinds and FQCN. | `src/Adapter/Grouping/CandidateFilter.php`; `tests/Unit/CandidateFilterTest.php` |
| Grouping and threshold | Numeric groups incorporate naming context. Rewrite defaults to `minOccurrences=1`; detection finds candidates, not necessarily final changes. | Validate the CLI threshold; compare final bytes, not candidate counts, to determine changes. Do not key numeric findings solely by value. | `src/Core/Disenchanter.php`; `src/Factory/DetectorFactory.php` |
| Scope | Default detector uses `DisenchantScope::default()`, which ignores `tests/**`, `fixtures/**` and `var/**`; direct constructor defaults differ. Path/value filters exist; namespace fields are ignored. | Pass stable relative paths. SDK owner: expose supported scope via reviewed composition; reject namespace options until implemented and tested. | `src/ValueObject/Scope/DisenchantScope.php`; `src/Adapter/Detection/ScopeFilter.php`; `tests/Unit/Adapter/ScopeFilterTest.php` |
| Heredoc and limits | Default heredoc size is 4,096; detector's default source ceiling is 1,000,000 bytes and cache holds 32 entries. Detection is not incremental parsing. Documentation says heredoc limit zero is unlimited, but visitor comparison skips nonempty bodies at zero. | SDK owner: resolve zero-limit discrepancy with tests. CLI owner: reconcile configurable per-file/total limits with SDK limits and avoid streaming claims. | `src/ValueObject/Scope/DisenchantScopeInterface.php`; `src/Adapter/Detection/MagicLiteralVisitor.php`; `src/Adapter/Detection/Detector.php` |
| Promotion | Default target order is flag set, backed enum, class constant; optional FQCN conversion is first when enabled. Independent target toggles are not exposed by the top-level factory. | Test targets separately and in combination, including raw numeric tokens, valid identifiers, float closed sets and enum runtime semantics. Report only actual selected actions. SDK owner resolves failures found. | `src/Factory/PromotionTargetFactory.php`; `src/Adapter/Rewriting/BackedEnumTarget.php`; `src/Adapter/Rewriting/FlagSetTarget.php`; `tests/Unit/Adapter/BackedEnumTargetTest.php` |
| Naming | Factory accepts policy and dictionary, but detection uses a separately constructed default resolver. Dictionary JSON silently ignores non-string entries. | Validate dictionary input strictly; SDK owner: test displayed candidate names against promoted names under configured policy/dictionary and address discrepancies. | `src/Factory/DisenchanterFactory.php`; `src/Adapter/Naming/DictionaryNameResolver.php` |
| Preview | `rewrite(..., dryRun: true)` records a plan but returns original source; `rewriteWithSemConv()` has no dry-run flag. | Calculate proposed final bytes with a non-writing composition; recorder events and candidate counts are not a final diff. Test check/fix parity. | `src/Core/Disenchanter.php`; `tests/Unit/DisenchanterDryRunTest.php` |
| Rewrite | Line-based rewriting skips some missing anchors and has special multiline handling; test presence does not establish all-edits-applied semantics. | SDK/CLI owners: test missing anchors, same-line occurrences, collisions, newlines and malformed output before unattended fixes; detect failures rather than silently claim success. | `src/Adapter/Rewriting/LineBasedRewriter.php`; `tests/Unit/LineBasedRewriterTest.php` |
| SemConv | Default `Generated\SemConv` / `SemConv.php`; collector merges generated-format entries and rejects differing values, but regenerates registry content. An injected store saves during collection, even when existing source is supplied. | Use no store or a proven non-writing store for planning. Validate registry preservation and malformed input; stage and commit outputs separately. Enum artifacts are not registry placements. | `src/Adapter/SemConv/SemConvCollector.php`; `src/Adapter/SemConv/FileSemConvStore.php`; `tests/Unit/Phase5SemConvStoreTest.php` |
| Verification | Optional SDK observer runs `php -l` on source, not the generated registry; dry-run skips it. | CLI owner: verify every proposed output in a separate bounded subprocess with timeout, private temporary files and cleanup; syntax is not semantic correctness. | `src/Adapter/Reporting/PhpLintObserver.php`; `src/Core/Disenchanter.php` |
| Recording | No-op recorder by default; JSON and SARIF recorders retain artifacts in arrays. SARIF is not a location-rich findings report. | CLI owner: separate bounded, redacted result model from artifacts; do not advertise bounded SARIF or delivery guarantees. | `src/Adapter/Reporting/JsonReportRecorder.php`; `src/Adapter/Reporting/SarifRecorder.php` |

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

These are identified tasks, not approvals to change public contracts or evidence that
the corresponding fixes have been implemented.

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

| Probe | Observed behavior | Required work |
|---|---|---|
| Typed result and exits | Bridge renders payload; success maps to 0 and other returned statuses or bus exceptions to 1. An object payload without serializer failed. | Generic CommandIt result rendering/exit extension or thin CLI-owned mapper; test every category and output failure. |
| Repeated options | `--include=a --include=b` delivered only `b`; bridge does not project `VALUE_IS_ARRAY`. | Generic repeatable option metadata and projection, with list-presence semantics. |
| Boolean presence | Symfony bridge parsed `--force src`, but rejected `--no-force` and drops false values before resolution. | Negatable flags and explicit presence; don't insert default values into the CLI layer. |
| Aliases and paths | `-f` rejected; one positional supported; `--force -- -src` accepted a leading-dash path, second positional rejected. | Generic aliases and variadic positional projection; subprocess tests of `--`. |
| Errors and streams | Raw thrown message was sent to stderr with `ConsoleOutput`; failed result payload went to stdout; without error stream the bridge falls back to output. Coercion precedes dispatch try/catch. | Safe diagnostics, structured result/diagnostic stream policy, and explicit fallback/error mapping. |
| Raw parser | `--force src` consumed `src` as the boolean value and then reported missing path; repeated options overwrote earlier values. `--force -- -src` succeeded. | CommandIt owner: fix arity and define repetition/terminator semantics. Do not use it as the CLI application. |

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

## Cross-Package Work Register

These local planning entries track proposed work; they are not external issues, assigned
owners, approved signatures or claims of completed implementation. Link actual reviews
and issues when available. Package names indicate the likely owning boundary.

| ID | Boundary | Work and acceptance evidence |
|---|---|---|
| P0-01 | CLI | Review namespace, versioned config/result fields, option names, diagnostic codes, process precedence and the finite defaults above. Include redaction, invalid-version and incomplete-result cases. |
| P0-02 | CLI | Review discovery, explicit exclusions, empty matches, root ambiguity, symlink races, registry boundaries and partial-write ordering against security requirements. |
| P0-03 | CommandIt / CLI | Review generic repeatable/negatable options, aliases, variadic paths, typed result rendering, streams and exit mapping; document compatibility and choose approved upstream changes or a thin package-owned projection. Exercise real argv and bus parity. |
| P0-04 | DisenchantIt SDK | Propose composition for supported scope and other missing controls, with factory parity, naming/dictionary and promotion tests; reject namespace filtering until separately implemented. Review any public interface compatibility. |
| P0-05 | DisenchantIt SDK | Investigate heredoc zero-limit contract, rewrite missing anchors, promotion edge cases and SemConv registry preservation/store effects. Add regression tests and document contract decisions before unattended fixes. |
| P0-06 | ConfigureItRunit / RunIt | Separate bridge mapping tests from secure publication tests, assess all resulting failures and verify health reporting. Decide whether delivered measurements are required; if so review a safe bounded policy, never bypass classification. Validate actual release versions. |
| P0-07 | SDK / ConfigureItRunit / RunIt docs | Separately review and correct PHP and enum drift, subkind/recorder and SemConv side-effect claims, bridge callback example, and conflicting RunIt security-status documentation. |
| P0-08 | CLI / release | Re-solve the implemented package and optional integration, verify a clean consumer and split-checkout QA, and run supported PHP/Linux, security, quality and downstream compatibility gates. |

## Maintainer Approval Checkpoints

The maintainer must explicitly approve the following decisions before the Phase 0 gate
is marked complete. Record the decision, approved scope and a link or reference to the
approval here; an unchecked item is not approval. Later implementation and release
verification remain separate, and any material change to an approved contract or
security default requires renewed review.

- [ ] **Security-sensitive defaults:** approve or revise the P0-01 and P0-02 proposals
  for configuration trust and discovery, root and symlink boundaries, exclusions,
  filesystem and partial-write behavior, finite resource and report limits, redaction,
  and subprocess verification. Approval reference: pending.
- [ ] **CommandIt contract:** approve the concrete P0-03 projection approach and any
  public CommandIt contract changes, including input presence, result/exit mapping,
  streams, compatibility impact and migration. Approval reference: pending.
- [ ] **DisenchantIt SDK contract:** approve the concrete P0-04 composition changes and
  any public compatibility effects; review P0-05 contract decisions needed by the CLI.
  Approval reference: pending.
- [ ] **RunIt integration boundary:** approve the concrete optional dependency and
  composition approach and whether delivered configuration measurements are required
  (P0-06), including any necessary publication-policy changes and compatibility impact.
  Approval reference: pending. Resolution and verification against release versions
  remain required before an affected release.

## Outstanding Phase 0 Gate Work

Review the proposals, matrix and dependency evidence; approve concrete cross-package
contract changes and link their tracking/reviews. The phase gate remains open until
the required approvals and tracked upstream tasks exist. The measurement mismatch is
an identified downstream compatibility risk; safe resolution and end-to-end release
verification are required before an affected release, not proof that all planning
must stop. Completing Phase 0 will not itself establish later integration tests pass.
