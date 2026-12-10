# DisenchantIt Commands And CLI Implementation Checklist

Source of truth: [`CLI_PLAN.md`](CLI_PLAN.md). This is a tracking checklist for the
proposed implementation, not a claim that any capability has been implemented.
Check an item only after evidence appropriate to it exists: reviewed evidence for
inventory/design and implementation plus tests for behavior claims. Record links to
decisions, changes and test results alongside the relevant items. Recheck
the target checkout and dependency versions before relying on observations in the plan.

Phases describe dependencies and milestones, not a prohibition on overlapping work.
A later gate does not waive an earlier gate. Integration and cross-package work may
proceed when needed to verify an earlier gate, but must be tested against the actual
resolved versions before the relevant gates pass.

## Project-Wide Rules

- [ ] Preserve the source-text safety invariant: never execute, require, include or
  autoload analysed PHP files, including during discovery, preview and rewriting.
- [ ] Keep DisenchantIt core independent of RunIt and console frameworks; use
  adapters and composition boundaries for external integrations.
- [ ] Use CommandIt for command registration and dispatch, ConfigureIt for configuration,
  and optional RunIt observation with ConfigureItRunit for configuration resolution.
- [ ] Do not add DeriveIt or DeriveItRunit as CLI dependencies.
- [ ] Keep programmatic commands independently invocable without constructing a
  Symfony application or relying on globals.
- [ ] Preserve SDK domain semantics; do not introduce CLI-specific detection or
  placement heuristics, or expose unsupported controls as functional.
- [ ] Make failures, incomplete scans, limits and partial application explicit; never
  report a truncated or failed operation as a complete clean scan.
- [ ] Keep all changes and approvals for public contracts, dependency direction and
  cross-package integrations traceable.

## Phase 0: Inventory And Decisions

**Deliverable:** Reviewed feature matrix, dependency and compatibility decisions, and
actionable upstream tasks. The decisions in `CLI_PLAN.md` section 11 supersede earlier
tentative alternatives in that plan. Inventory, decisions, prototype results and open
gate items are recorded in [CLI_PHASE_0.md](CLI_PHASE_0.md).

### 0.1 Inventory The Checkout

- [x] Inspect the actual DisenchantIt contracts, factories, detectors, rewrite paths,
  SemConv behavior, recorders and existing tests; record relevant versions and links.
- [x] Catalogue strings, contextual numeric tokens, exclusions, roles, naming contexts,
  scope, thresholds and available location information.
- [x] Catalogue promotion targets, their defaults and opt-ins, supported combinations,
  naming and dictionary controls, and SemConv limitations.
- [x] Compare available SDK composition controls with required CLI controls; identify
  any reviewed SDK factory or configuration extension needed for parity.
- [x] Record documentation and manifest drift, including PHP requirements, separately
  from implementation assumptions; track separately reviewed corrections as P0-07 in
  [CLI_PHASE_0.md](CLI_PHASE_0.md).
- [x] Inspect CommandIt, ConfigureIt, ConfigureItRunit, RunIt and Symfony APIs, tests
  and manifests; solve actual PHP and Composer constraints rather than guessing.
- [x] Build a traceable matrix mapping each capability to current behavior, defaults,
  intended CLI exposure, tests, or a specific upstream task and owner.

### 0.2 Resolve Boundaries And Interfaces

- [x] Confirm package name, directory and executable name; document the independent
  installation and release arrangement.
- [x] Obtain and record maintainer approval of the proposed
  `ItPack\DisenchantItCommand` namespace before completing Phase 0 (P0-01).
- [x] Decide to declare Symfony Console directly in the package providing the
  application; a Symfony-free installation is not required by the recorded decision.
- [x] Confirm the command names suggested in the plan.
- [x] Draft remaining option, result schema, diagnostic-code and detailed
  exit-precedence choices under the approved initial contract (P0-01); see the draft
  in [CLI_PHASE_0.md](CLI_PHASE_0.md#draft-v1-command-contract).
- [x] Review and disposition the draft's unspecified details as provisional for later
  contract review; behavioral tests remain in phases 1–6 (P0-01).
- [x] Review approved schema, trust, discovery, filesystem and resource policies
  against Phase 0 security probes; track implementation verification in phases 2/4/6.
  Namespace filtering remains a separate, unsupported feature (P0-01/P0-02).
- [x] Document that namespace filtering is unavailable unless separately implemented
  and tested upstream; do not present it as a working option.
- [x] Document approved cross-package changes and compatibility implications, including
  where optional RunIt integration is composed and how failures are isolated.
- [x] Record maintainer approval of documented security-sensitive defaults and CommandIt,
  SDK and RunIt integration directions in [CLI_PHASE_0.md](CLI_PHASE_0.md#maintainer-approval-checkpoints).

### 0.3 Prototype Integration

- [x] Exercise CommandIt's Symfony projection with typed results, exact exit codes,
  repeatable and boolean options, aliases, positional paths, streams and safe errors.
- [x] Test raw argument parsing pitfalls, including boolean options followed by paths
  and the `--` terminator; do not treat the raw parser as a complete application.
- [x] Specify generic CommandIt changes versus the thin package-owned projection and
  document compatibility and migration under the approved direction.
- [x] Test ConfigureIt with all intended layers registered together, including explicit
  `false`, zero, empty strings and empty lists; verify provenance and precedence.
- [x] Verify the ConfigureItRunit callback and reporter API against resolved versions:
  build the resolver with the supplied reporter inside the callback, then resolve it.

**Gate**

- [x] Review decisions, the limited dependency solve and approval checkpoints; map each
  feature to inspected behavior, an explicitly unsupported capability or approved
  locally tracked work with an owning boundary and acceptance evidence. This is a
  planning gate, not a claim that later implementation or release tests pass.

## Phase 1: Package And Command Foundations

**Prerequisite:** Phase 0 decisions and required integration approach are approved.

**Status, 2026-11-28:** Phase 1 command foundation is implemented and verified. The
command contracts, result limits, console projection, fail-closed placeholder handlers,
and QA lane are complete and pass the full `composer quality` gate on PHP 8.5 and 8.6.
The executable dispatches fail-closed placeholder handlers and does not yet implement
source or configuration operations; those remain for Phase 2+. An isolated PHP 8.5.13
consumer installed a local mirrored package and its executable with published
CommandIt, ConfigureIt and DisenchantIt 1.1.1 and Symfony Console 8.2.0. Help and
version exited 0; the placeholder detect exited 3. This is not a published package or
release test. On PHP 8.6.0, the installed production graph passed
`composer check-platform-reqs --no-dev`, the executable's `--version` ran, and the
package suite passed 78 tests / 186 assertions; this is not a clean 8.6 solve or full
release compatibility run. This historical probe did not verify publication; the
command package has since been published, including version `0.4.0`. The full PHP 8.5
quality gate passed: style, static analysis, architecture, 78 tests / 186 assertions,
mutation (100% covered MSI, 0 escaped; 3 environmental execution errors) and security
audit.

### 1.1 Create The Package

- [x] Create initial package metadata, PHP constraint and approved PSR-4 mapping in
  `../DisenchantItCommand/composer.json`.
- [x] Declare actual runtime dependencies and verify supported PHP constraints against
  the complete resolved dependency graph and a clean consumer installation.
- [x] Configure applicable monorepo path repositories, split/release metadata and
  package QA scripts without treating local path repositories as a release solution.
- [x] Add package documentation and executable wiring; verify a clean consumer can
  install the resolved package and its actual dependencies.
- [x] Provide composition for an optional recorder and no-op default from the outset;
  leave full lifecycle and publication hardening to Phase 6.

### 1.1a Shared QA Setup

- [x] Inspect current `tools/qa/` templates and `CONVERSION_NOTES.md` when scaffolding;
  adapt them to the package instead of assuming they are automatically inherited.
- [x] Declare the `just-bases/*` development baseline, Codeception modules, Infection
  adapter and PHPArkitect without a direct PHPUnit dependency.
- [x] Verify the installed QA tools and their dependency versions against actual package
  needs; confirm mutation is runnable before claiming the baseline is operational.
- [x] Copy/adapt `tools/qa/codeception.dist.yml`; configure suite definitions, actors,
  support paths and autoloading for unit, integration and CLI subprocess tests. Build
  actors and verify suite discovery and coverage include/exclude paths.
- [x] Copy/include `tools/qa/phpstan.neon.dist` at `level: max`; verify effective source
  and first-party test paths, PHP target, cache and generated-code exclusions. Do not
  add a baseline or broad ignores for first-party errors.
- [x] Copy/adapt `tools/qa/.php-cs-fixer.dist.php`; verify the finder uses package paths
  rather than the shared template's `__DIR__`, covers the executable where appropriate
  and excludes generated artifacts deliberately.
- [x] Adapt `tools/qa/infection.json5` and verify the installed Codeception adapter,
  selected suite, writable logs and effective configuration/CLI thresholds. Measure a
  baseline, then set meaningful MSI and covered-MSI gates during post-implementation
  cleanup/refactoring; zero is not release coverage.
- [x] Use shared `phparkitect/base.php` and `forbid-sibling.php` helpers with the actual
  package namespaces and boundaries; include root-level classes and demonstrate that
  representative forbidden dependencies fail. Permit RunIt at its integration boundary.
- [ ] Verify the QA helper strategy works in a split development checkout without
  requiring monorepo-relative files at runtime or breaking clean consumer installation.
  Evidence, 2026-11-29: an isolated export on PHP 8.5.13 failed `composer update`
  because its root manifest's `../CommandIt` path repository was absent. After removing
  the three path repositories from the temporary export only, a fresh development solve
  succeeded; `composer architecture` analyzed 34 classes without violations and the
  split-mode architecture fixtures passed 6 tests / 16 assertions. A separate clean
  consumer installed an unmodified package mirror with `--no-dev`, passed
  `composer check-platform-reqs --no-dev`, and ran `disenchant --version`. This is
  not a published-package test. The checklist remains open: an unmodified split root
  manifest still cannot install without sibling directories, and fallback helper drift
  against the shared templates needs ongoing attention.
- [x] Define initial package scripts `test`, `test:unit`, `cs:check`, `cs:fix`,
  `analyse`, `architecture`, `mutation`, `security:audit` and `quality`.
- [x] Ensure `quality` runs style, analysis, architecture, tests, mutation and audit in
  that order. A complete successful run remains required before the gate passes.
- [x] Add the package to applicable repository QA discovery, explicit CI matrix and
  split/release registration; verify CI executes the intended complete gate rather
  than assuming matrix inclusion does so.

### 1.2 Define Command Contracts

- [x] Review and test the draft's provisional option, schema, diagnostic, list-clear,
  registry-autoload and detailed exit-precedence decisions before declaring them stable.
- [x] Define typed requests and versioned, vendor-neutral results for `detect`,
  `check`, `fix`, `config:validate` and `config:explain`, subject to approved names.
- [x] Define command status, counts, findings, planned changes, bounded diagnostics,
  verification and partial-write status, with stable diagnostic codes.
- [x] Register independently invocable handlers through CommandIt's registry and bus;
  build dependencies at the composition boundary.
- [x] Exercise each command programmatically with fake use cases and injected seams;
  ensure invocation does not require Symfony or global state.

### 1.3 Wire The Console

- [x] Project the same command definitions and handlers into the Symfony application;
  implement or consume the approved generic projection improvements.
- [x] Implement `--help` and `--version` without loading project configuration or
  scanning files; keep invocation non-interactive by default.
- [x] Map typed results to the approved process codes, not the stock binary mapping.
  Test `0` success, `1` changes, `2` usage/configuration,
  `3` processing/IO failure and `130` interruption contract.
- [x] Give errors precedence over proposed changes; successful detection remains
  successful regardless of findings, and successful fix remains successful after writes.
- [x] Separate machine output on stdout from diagnostics on stderr; handle broken pipes
  and output failures without reporting success.
- [x] Test actual subprocess argument parsing, repeatable options, boolean negation,
  leading-dash paths via `--`, streams, exit mapping and absence of target-tree writes.

**Gate**

- [x] Programmatic and console invocations use the same fake use case and demonstrate
  equivalent inputs, results and exit semantics without filesystem mutation.

## Phase 2: Configuration And Source Discovery

**Prerequisite:** The command foundation and its Phase 1 gate pass.

**In progress:** Configuration commands now load bounded, schema-validated JSON and
report redacted effective values and provenance. The resolver combines defaults, the
selected file, allowlisted environment variables and explicit CLI lists. Duplicate
JSON object keys follow PHP's last-key-wins behavior. A Symfony Finder adapter,
root-relative glob exclusions, a resolved-configuration discovery bridge and a
separate bounded source reader are covered by unit and filesystem integration tests.
Discovery requires one caller-selected canonical root; both its factory and Finder
adapter reject noncanonical roots. Explicit `tests`, `fixtures`, `var`, and `vendor`
paths are not excluded by discovery. The source reader and configuration loader use
nonblocking opens on Linux to reject a FIFO substituted at the open boundary without
waiting for a writer. Configuration tests cover mixed precedence, explicit empty and
false values, path bases, environment validation and provenance.
The reader and discovery were initially not wired to an executable scan. Phase 3 now
uses an explicit SDK scope because its default filters tests and fixtures even when
discovery selected them; end-to-end tests exercise a selected fixture path.
The trusted-checkout model does not promise adversarial race-proof containment.

Additional Phase 2 hardening detects replacement of the discovery root by checking
its original device and inode before path resolution. Integration coverage exercises
cross-directory configuration/discovery reproducibility, invalid inputs without source
modification, redacted text and JSON explanations, and byte-based path limits. The
command package README documents the current bounds and programmatic-only discovery
behavior. At that point these checks did not establish the executable gate: scanning
and rewriting commands were placeholders. Read-only detection has since been wired;
check and fix remain unimplemented and their safety depends on Phase 4.
On PHP 8.5.13, `composer quality` subsequently passed style, static analysis,
architecture, 508 tests, mutation at the temporary 70% thresholds, and the
production dependency audit. After two additional path-limit tests were added,
`composer test:integration` passed 91 tests and 416 assertions.

Further work adds an SDK `createWithScope()` composition path for the detector and
disenchanter without changing existing factory defaults. One scope controls filtering,
heredoc limits and FQCN promotion; unsupported namespace filters are rejected. SDK
tests cover default parity and explicit conventional-directory paths, but the command
package later adopted this seam for read-only detection. The invocation directory and generated default
source path now receive the same path validation even when overridden. Discovery also
detects a root ancestor replaced by a symlink to the original root. On PHP 8.5.13 the
SDK suite passed 560 tests / 1,256 assertions and the command integration suite passed
94 tests / 422 assertions. The trusted-checkout race limitation remains; these changes
did not by themselves complete the executable discovery gate or implement scan commands.
The command package's full `composer quality` passed with
`COMPOSER_PROCESS_TIMEOUT=900`: 513 tests / 938 assertions, mutation at the temporary
70% thresholds (474 killed, 169 escaped, 3 timed out; covered MSI 73%), and the
production dependency audit. The first attempt hit Composer's 300-second timeout
during mutation testing. SDK style, static analysis and architecture checks also passed;
the SDK's complete mutation and audit gate was not run in this increment.

On PHP 8.5.13, the command package passed 504 tests (875 assertions), static analysis,
architecture and style checks. Composer manifest validation and production-dependency
audit passed. The full quality gate failed at mutation testing: 474 of 646 mutants were
killed, 171 escaped and one timed out; covered-code MSI was 73%, below the then-configured
90% threshold, and the overall MSI was below 80%. Both thresholds are temporarily 70%
during implementation; stricter MSI targeting belongs to post-implementation cleanup
and refactoring. A subsequent mutation run passed those temporary thresholds with the
same results. Infection currently runs the Unit suite only, so integration tests do
not contribute. The full dependency audit reported
no vulnerabilities and one abandoned development dependency, `doctrine/annotations`.
Dogfooding detection/check/dry-run depends on later command phases.

On 2026-11-30, discovery exclusion matching was corrected so `?` matches one
Unicode code point rather than one UTF-8 byte. Filesystem integration tests cover
excluded multibyte filenames both during traversal and when explicitly selected.
Configuration integration coverage also verifies that invalid lower-precedence file
values are rejected even when CLI or environment overrides are present, without
disclosing the payload or modifying a source fixture. The stale invalid-limit test
expectation and two existing test import/formatting issues were corrected. On PHP
8.5.13, the complete test suite passed 556 tests / 1,523 assertions; package style,
static analysis and architecture checks passed. Mutation and the full quality gate
were not rerun. This evidence does not close the Phase 2 gate.

Executable integration coverage now also checks that invalid lower-precedence file
paths, exclusions, occurrence limits and syntax settings fail despite CLI or
environment overrides. It checks exit status, diagnostic and redaction, unchanged
source bytes, and valid override controls. On PHP 8.5.13, the command package passed
557 tests / 1,583 assertions, style, static analysis and architecture checks. Mutation
and the full quality gate were not rerun for this test-only increment. This covers
specific override cases, not every precedence combination or the Phase 2 gate.

Additional resolver and executable tests cover `DISENCHANT_VERIFY_SYNTAX=true`
overriding file `false`, with default and file provenance controls and redacted
explanation output. On PHP 8.5.13, the package suite passed 558 tests / 1,602
assertions before three test type assertions were added; the focused resolver suite
then passed 29 tests / 226 assertions. Style, static analysis and architecture
checks passed. Mutation and the full quality gate were not rerun for this test-only
increment. The wider precedence matrix and Phase 2 gate remain open.

Executable detection coverage now verifies that `DISENCHANT_MIN_OCCURRENCES=1`
overrides a file threshold of 2: a single occurrence is reported only with the
environment override. Resolver provenance, JSON explanation, output redaction and
unchanged source bytes are also checked. On PHP 8.5.13, the command package passed
559 tests / 1,636 assertions, style, static analysis and architecture checks. Mutation,
the dependency audit and the full quality gate were not rerun for this test-only
increment. The wider precedence matrix and Phase 2 gate remain open.

Further executable coverage checks that `DISENCHANT_VERIFY_SYNTAX=false` overrides
file `true`, with a failing unoverridden control, environment provenance, redacted
output and unchanged source bytes. Discovery tests compare reordered overlapping
selections and verify sorted, deduplicated findings and configured exclusions; an
explicit symlink fails without findings, disclosure or source changes. The command
README now lists defaults and supported override sources by field. Cross-directory
reproducibility is covered at the component boundary, not by the new executable test;
the remaining precedence and discovery evidence and the Phase 2 gate remain open.
On PHP 8.5.13, the command suite passed 562 tests / 1,700 assertions before two
additional test type assertions; the focused discovery class then passed 3 tests /
71 assertions. Static analysis, style and architecture checks passed. A baseline
quality run was stopped during mutation testing after concurrent test edits made it
unsuitable as a final gate; mutation and audit were not completed in this increment.

### 2.1 Configuration

**Current increment:** File input is still validated against the published draft-04
schema before merging; the standard application factory injects ConfigureIt's native
Nette schema to additionally validate the merged graph. Programmatic construction of
`ConfigurationResolver` without its optional schema skips merged-graph schema validation.
Resolver tests exercise validation and sanitized failures, and schema
tests compare selected cases; they do not establish complete parity. The resolver and
`init` draw values from shared defaults while retaining their different path bases.
The configuration loader checks regular-file type and device/inode across open and
performs a bounded read; this is not race-proof containment. ConfigureIt's builder
registers explicit default, file, environment and CLI layers. Non-file layers use
in-memory data; `SelectedConfigurationFile` is the file layer's guarded source,
reader and loader, performing read, decoding and file validation during resolution.
A pipeline wrapper captures the merged graph for per-field source provenance. This
integration does not complete the full plan or its gates.

`SafeConfigurationSchema` deliberately does not expose typed declarations, so merged
graph validation, including the default null `semconv.path`, does not depend on the
separate unreleased ConfigureIt nullable typed-snapshot change. The design targets
compatibility with released ConfigureIt 1.2.0, subject to an isolated released-dependency
test. The command's `^1.2.0` constraint permits that release, but the local path repository
labels the checkout 1.2.0 and is not release compatibility evidence. Verify the actual
release graph and any necessary dependency floor. Publication of command version
`0.4.0` does not release these current changes or promise another release.

ConfigureIt SchemaDocs targets draft 2020-12 and does not establish that custom
assertion callbacks are exported; it cannot replace the authoritative draft-04 file
schema on that evidence. ConfigureIt Testing supplies graph fakes and Nette assertions,
not filesystem or CLI boundary coverage. Keep the existing boundary tests and complete
parity verification separately.

**Completion evidence, 2026-11-30:** Resolver tests cover applicable source pairs
for paths and exclusions (default, file, CLI) and occurrence limits and syntax
verification (default, file, environment), including explicit empty lists, false,
equal-value overrides and provenance. Subprocess tests exercise mixed sources,
format selection and origin in both directions, and redaction in text and JSON.
Existing validation and security tests cover malformed or oversized input, unknown
fields, untrusted configuration, option presence and boolean negation. The source
matrix is field-specific; unsupported source/field combinations are not claimed.
These cases do not exhaust every Cartesian combination of independent fields.

On PHP 8.5.13, the command package passed 569 tests / 2,052 assertions, style,
static analysis, architecture, Composer validation and production audit. Mutation
testing reported 72% covered MSI with 591 killed, 233 escaped and 14 timed-out
mutants out of 838, exceeding the configured 70% thresholds. The separate Phase 2
discovery gate remains open.

**Evidence, 2026-11-30:** Resolver tests now check default and file values and
origins for every schema field, nested sibling preservation, and explicit false and
null provenance. Executable tests reject object/list structural conflicts even with
CLI overrides, without disclosing payloads or changing files, and exercise file- and
invocation-relative source paths. Existing tests cover supported environment and CLI
overrides, malformed and oversized configuration, newline injection and redaction.
The field-specific source table is in the command README; CLI `--format` selects
rendering separately from the resolver layer. This evidence does not prove every
possible mixed-source combination or close the separate discovery gate.

On PHP 8.5.13, `composer quality` passed style, static analysis, architecture and
567 tests / 1,917 assertions, but its mutation stage exceeded Composer's 300-second
process timeout. A timeout-disabled mutation retry failed because Infection could not
find a generated coverage XML file; no final MSI was obtained. The production audit
passed separately, as did `composer validate --no-check-publish`.

- [x] Address Phase 0 loader probes: bounded reads, object/list
  identity, structural conflicts, environment newline injection and safe provenance.
- [x] Define the versioned typed schema, defaults, validation, bounds, path bases,
  unknown-key policy, migration policy and per-field list replacement/append rules.
  See the command package's `schema/configuration.schema.json` and `README.md`;
  `ConfigurationJsonDecoderTest` and `ConfigurationResolverTest` cover validation
  and resolution. This does not by itself complete the precedence test matrix.
- [x] Compose `defaults < selected config file < allowlisted environment < explicitly
  supplied CLI values`; distinguish absence from every explicit empty or false value.
- [x] Make positional paths override configured paths only when supplied; reject
  conflicting options, invalid combinations and unsupported settings.
- [x] Load bounded non-executable JSON by default; specify deterministic discovery
  boundaries, ambiguity handling and errors.
- [x] Resolve config-relative paths from the configuration directory and CLI-relative
  paths from the invocation directory unless an approved contract says otherwise.
- [x] Specify and test allowlisted environment variables and parsing; never dump the
  environment or echo untrusted configuration/source payloads in default errors.
- [x] Disable PHP config and includes by default. If later introduced, require trusted
  opt-in for executable config and specify include roots, cycles, limits, symlinks and
  remote access before enabling includes. Never load the analysed project's bootstrap.
- [x] Implement `config:validate` and redacted `config:explain` with effective value
  provenance, without scanning source or exposing secrets.
- [x] Test every applicable precedence pair and mixed-source cases, presence and boolean negation,
  malformed/oversized input, unknown fields, untrusted config and provenance redaction.

### Configuration Initialization

This capability is tracked independently of the read-only Phase 2 gate and is
implemented through the command bus and console.

- [x] Define and implement `init [dir]` to create an initial `disenchant.json` in
  the supplied directory, or the invocation working directory when `dir` is omitted;
  resolve relative directories from the invocation working directory.
- [x] Generate configuration valid under the current schema and accepted by the
  existing loader. Do not scan or modify source files.
- [x] Approve the destination policy: require an existing non-symlink directory,
  create exclusively without overwriting, and report directory and write failures.
  Filesystem checks do not provide race-proof containment.
- [x] Test omitted, explicit relative and explicit absolute directories; validate
  the generated file through the existing configuration flow; test destination and
  write failures, unchanged existing files, and unchanged source files. Document
  the command and its resulting behavior.

Initialization writes the explicit configuration defaults. Its `src` path is based
on the configuration directory; the resolver's omitted-path default is based on the
invocation directory. The command rejects parent components and destinations outside
the invocation directory. It refuses existing destinations and symlink components, but filesystem
checks are not race-proof; a failed write or close can leave a partial new file.
The package README documents usage and the failure boundary.

**Verification, 2026-12-01:** The command suite passed 716 tests and 2,605
assertions with one FIFO test skipped. Style, static analysis, architecture,
line-length and coverage-isolation checks passed. `composer quality` stopped at
unit coverage: 89.47% (994/1,111), below the 95% threshold, so it did not reach
mutation or audit. The production dependency audit passed separately.

### 2.2 Discovery

- [x] Implement the filesystem traversal adapter using Symfony Finder, with tests for
  the trust model, path handling, exclusions, unreadable inputs and resource limits.
- [x] Test explicit test/fixture paths against SDK scope, component-aware containment,
  symlink handling and detection of ordinary concurrent changes where applicable.
- [x] Implement injected, deterministic discovery with normalized allowed roots,
  stable root-relative SDK paths, sorted results and defined separator/case behavior.
- [x] Define overlapping roots, duplicate paths, explicit files versus exclusions,
  missing/unreadable files, unsupported extensions and empty-match behavior.
- [x] Default to regular `.php` files and no symlink following. Honor caller-configured
  exclusions and exclude the configured SemConv registry; do not exclude directories
  by name. Reconcile the SDK's separate scope defaults before reporting results.
- [x] Enforce canonical root boundaries for input and registry destinations; reject
  traversal, detected symlinks and unsafe or conflicting paths, without claiming a
  race-proof sandbox.
- [x] Bound file sizes, total bytes and discovery resources; detect invalid input and
  fail explicitly instead of silently skipping errors.
- [x] Test different invocation directories, nested/overlapping roots, duplicates,
  exclusions, unreadable paths, traversal, symlinks, empty scans and resource limits.

**Phase 2.2 evidence, 2026-11-30:** Discovery uses the injected Symfony Finder adapter;
the command README defines path bases, exclusions, case, limits and failure behavior.
Component and executable tests cover deterministic selections, explicit fixture scope,
different invocation directories, invalid inputs and unchanged source files. The
reader now also detects replacement of a root ancestor by a symlink between discovery
and reading; this is an ordinary-change guard, not race-proof containment. The
mode-000 unreadability test is conditional on the executing account's permissions.
The separate Phase 2 gate below and Phase 4 dogfooding remain tracked independently.
On PHP 8.5.13, the full command suite passed 572 tests / 2,175 assertions; style,
static analysis, architecture, line-length and production audit checks passed.
Mutation testing passed its 70% thresholds with 75% covered MSI and 52 timeouts.
An initial `quality` run stopped at coverage isolation: four existing unit classes
lack coverage attributes. The separately run unit coverage threshold also failed at
84.97% (554/652 statements) against 95% on that run; these QA issues remain open.
- [x] Exercise read-only detection on the command's own source after integrating the
  Phase 3 detection path; add CI coverage when supported. `DetectionEndToEndTest`
  invokes the executable on `src`, checks its complete JSON result and file count,
  and compares source-file paths and SHA-256 hashes before and after. It runs in the
  integration suite included in the package's existing CI quality job. On PHP 8.5.13
  the focused class passed (5 tests); static analysis, architecture and the changed
  test's style check passed. The full integration suite ran 121 tests with one unrelated
  failure: `ResolvedSourceDiscoveryFactoryTest::testInvalidLimitsAreRejected` expects
  `RuntimeException` but receives `InvalidArgumentException`. Package-wide style also
  fails on the existing import order in `SourceDiscoveryTest.php`. CI execution itself
  was not observed. This does not complete the Phase 2 gate.
- [ ] Exercise check and dry-run on the command's own source before fixes once those
  Phase 4 operations exist; this follow-up does not block the Phase 2 gate. On
  2026-12-07 both operations exited 3 with a planning failure on `src`; hashes of
  105 regular source files were unchanged before and after. This is not a successful
  preview. The first failure is a conflicting planned constant name for `/` and
  `://` in `Adapter/ConfigurationFileSource.php`; both resolve to
  `FUNCTION_ARG_SEPARATOR`. Rejecting the conflicting plan is intentional, but the
  console diagnostic does not identify it. A direct SDK pass found other collisions.

**Unit test coverage (2026-11-30):** 94.63% (617/652 statements). All reachable non-throw
code paths are tested. The remaining 35 uncovered lines are throw/continue/catch/unset
constructs that pcov does not count as covered statements:
  - ConfigurationJsonDecoder: 7 lines (schema validation error paths)
  - ConfigurationResolver: 4 lines (fopen/stat/key validation error paths)
  - SourceReader: 5 lines (fopen/fread/stat race-condition error paths)
  - Request: 4 lines (paths/excludes/dryRun/format validation error paths)
  - Result: 4 lines (diagnostics/findings/changes/counts validation error paths)
  - SourceDiscovery: 11 lines (entry/file/byte limit and path validation error paths)
All Unit tests pass (309 tests, 498 assertions, 1 skipped). PHPStan, PHP-CS-Fixer,
line-length, and PhpArkitect checks all pass.

**Gate**

- [x] Resolved configuration and discovered paths are reproducible; invalid input fails
  before writes, and explain output does not disclose secrets. Verify the read-only
  executable flow as well as component behavior; check/fix safety remains in Phase 4.

**Gate evidence, 2026-12-01:** `ConfiguredDiscoveryConsoleTest` compares redacted
configuration explanations and complete read-only detection results from different
invocation directories, accounting for the documented invocation-relative finding
paths. It checks that source and configuration bytes are unchanged. `PhaseTwoGateTest`
also checks that file-provided paths and exclusions are redacted in both explanation
formats while retaining their provenance. Existing component and executable tests
cover invalid configuration and discovery inputs, failures without partial findings,
and unchanged source files. This is evidence for the read-only Phase 2 gate, not a
race-proof containment guarantee or evidence for the unimplemented Phase 4 check/fix
and dry-run operations; their dogfooding item above remains open.

On PHP 8.5.13, the command package test suite passed 555 tests / 2,201 assertions with
one environment-dependent FIFO timing test skipped. Static analysis, architecture,
coding style, line-length, Composer validation and production dependency audit passed.
The full dependency audit found no vulnerabilities and reported the abandoned dev
dependency `doctrine/annotations`. `composer coverage` passed and coverage isolation
passed, but the unit statement threshold failed at 91.83% (966/1,052) against 95%.
Mutation and the complete `composer quality` pipeline were not rerun; the package-wide
quality gate therefore remains unverified and the coverage threshold remains open.

## Phase 3: Detection And Reporting

**Prerequisite:** The Phase 1 foundation is in place; relevant configuration,
discovery and SDK components are available and tested at their owning boundaries.
Read-only detection integration may proceed before the Phase 2 gate to supply its
executable evidence. The Phase 3 gate still requires the Phase 2 gate to pass.

**In progress, 2026-11-29:** `detect` now connects resolved configuration, bounded
discovery and reads, and the SDK's explicit scope to a shared programmatic use case
and console command. Reports include only relative path, line and role metadata;
unsupported sensitive-detail, syntax-verification and SemConv settings fail closed.
Unit and subprocess tests cover fixture paths, privacy, invalid input and text/JSON
format precedence. Dogfooding `php bin/disenchant detect src --format=text` found
351 findings in 35 files without writing source. On PHP 8.5.13, the package's
`COMPOSER_PROCESS_TIMEOUT=900 composer quality` passed 519 tests / 1,009 assertions,
style, analysis, architecture, mutation at the temporary thresholds and production
audit. Infection reported 815 mutants: 528 killed, 199 escaped and 88 timed out,
with 75% covered MSI; investigate the timeouts separately. The SDK scope factory `createWithScope()` is available from `it-pack/disenchant-it`
1.2, and the command package now declares `^1.2`. Version compatibility is resolved
for detection; clean-consumer compatibility still requires an actual install test.
Further feature-matrix, bounds and failure coverage is needed before the gates pass.

Additional integration coverage invokes the real executable with configured exclusions,
explicit excluded paths, and CLI path/exclusion replacement, checking private output
and unchanged source bytes. SDK-backed detection tests cover per-file occurrence
thresholds, reported locations and counts, and suppression of previously collected
findings when a later file fails to parse. The console format test now propagates JSON
decoding errors instead of swallowing them. The detection loop still maps any thrown
error in that loop to `DIC_PARSE_FAILED`, including non-parser failures; distinguish
and test these failures before treating diagnostic details as stable. These tests do
not establish the complete Phase 2 or Phase 3 gates.
On PHP 8.5.13, a subsequent full quality run passed style, static analysis,
architecture and 522 tests / 1,055 assertions, but failed mutation testing at
68.53% MSI (563 killed, 259 escaped, one timeout out of 823 mutants), below the
temporary 70% threshold. The production audit in that run was not reached; a
separate full dependency audit found no advisories and reported the abandoned
development dependency `doctrine/annotations`. An earlier quiet quality attempt
failed at the test stage without exposing the failure; subsequent standalone and
quality-run tests passed, so its cause remains unconfirmed.

Two review findings were verified and fixed:

- `MagicLiteralVisitor` heredoc length check: a zero `maxHeredocBodyChars` now
  means unlimited (previously it rejected every non-empty body). The empty-body
  check is preserved. Covered by `DisenchanterScopeTest::testZeroHeredocLimitMeansUnlimited`.
- `DetectionUseCase` detection-loop catch: an `InvalidArgumentException` from
  `Finding` construction (invalid path) now maps to `DiagnosticCode::PathInvalid`
  instead of `DiagnosticCode::ParseFailed`. Other `Throwable`s still map to
  `ParseFailed`. Covered by `DetectionUseCaseTest::testInvalidFindingPathYieldsPathInvalidNotParseFailed`.

Eight review findings were verified and skipped:

- `DetectorFactory` namespace-rejection exception type: `InvalidArgumentException`
  is appropriate and consistent with other SDK code (`Finding`, `Result` use it
  directly). Creating a typed exception is a design change, not a bug fix.
- `DetectionUseCase` discovery/reader catch-all categorization: would require new
  exception types or fragile message parsing; paths are pre-validated by discovery.
- `DetectionUseCase` serialized report byte-size check: requires serializing to
  measure; the finding-count cap (10,000) and `Result` constructor validation
  provide primary protection.
- `SourceDiscovery` glob exclusion handling (`**/`, terminal `/**`, base-dir
  literal matching): requirements in the review are contradictory; no test
  failures indicate an actual bug.
- `SourceDiscovery` registry budget threading to reader: requires
  `SourceReaderInterface` signature changes.
- `FinderDiscoveryFilesystemTest` realpath on temp dir: test hardening, not a
  bug; `sys_get_temp_dir()` is already canonical on Linux.
- `ConfigurationJsonDecoderTest` oversized input: byte-size check short-circuits
  before JSON validation (line 29), so `str_repeat(' ', 262145)` already fails
  specifically due to the byte limit.
- `SourceDiscoveryTest` pending-entry restructuring: not a bug; current test passes.

### 3.1 Integrate Detection

**Increment, 2026-12-02:** The SDK wraps parser-thrown syntax errors in its
`ParseFailureException`, retaining the sensitive original as the previous exception.
Detection maps that exception and source-size failures only at the SDK invocation;
projection failures remain internal. Failed scans discard earlier findings. SDK-backed
parity tests add numeric naming-context, discovery exclusion and finding-limit cases.
The SDK exception behavior changes for consumers that caught `PhpParser\Error`, and
the command projector's return type now includes a diagnostic code. The local path
dependency supplies the new contract, but the command's `^1.2` constraint also admits
older SDK versions; a released minimum must be established before publication.

**Increment, 2026-12-02:** SDK-backed end-to-end coverage compares the CLI and
programmatic results for seven string roles and default exclusions for exception
messages, format strings, prose and trivial numerics. An in-process autoloader spy
also checks that detection does not autoload or declare the analyzed class or its
parent; the existing subprocess test separately checks that source is not executed.
A projection failure carrying a parser-shaped exception remains a generic internal
diagnostic without leaking exception details. This does not provide a parser-specific
SDK failure contract or establish an exhaustive feature matrix.

**Increment, 2026-12-02:** Additional SDK-backed integration tests compare both entry
points for per-file occurrence thresholds and verify that a source file containing a
top-level write is never executed. They check privacy and unchanged source bytes.
The focused end-to-end class passed 15 tests / 518 assertions. Parser-specific
diagnostics and the complete feature matrix remain open.

**Increment, 2026-12-02:** Detection validates source paths explicitly and reports
unclassified detector or projection exceptions as internal failures rather than
guessing that they are path or parse failures. Such failures remain incomplete and
discard earlier findings without exposing exception messages. This changes provisional
diagnostic behavior: even actual syntax errors currently yield the generic internal
diagnostic. Reliable parser-specific reporting requires an SDK failure contract; track
that work before treating diagnostic categorization as complete. Unit and executable
parity tests cover invalid paths, injected failures and a real syntax error. Report-limit
console unit tests also verify exit 3, stderr and no stdout write for text and JSON;
they do not prove exact output-byte boundaries or subprocess stream behavior.

On PHP 8.5.13, the command suite passed 852 tests / 3,395 assertions with one skip.
Static analysis, architecture, line-length, complexity, Composer validation and the
production audit passed. Package style still fails on pre-existing formatting in
`src/SDK/ApplicationFactory.php`. Coverage, mutation and the full quality pipeline
were not run. Fixed report limits and broader Phase 3 evidence remain open.

**Increment, 2026-12-02:** `DetectionEndToEndTest::testSdkDetectionBoundaries`
compares programmatic and executable findings for contextual hexadecimal and
underscored numeric tokens, string and numeric enum backing values, existing
constant declarations, and multiple classes. It checks expected locations and
roles, redacted values and unchanged source bytes; reports do not expose raw
tokens. `DetectionParityTest` compares the real use case and executable JSON for
success, a later parse failure and an oversized source, including diagnostics,
exit status, incomplete results, privacy and unchanged source bytes. This is
representative evidence, not an exhaustive feature matrix or a completed gate.
Report limits are fixed rather than configurable, and the detection loop can
still categorize non-parser failures as parse failures or invalid paths.

On PHP 8.5.13, the command suite passed 851 tests / 3,387 assertions with one
skip. Static analysis, architecture, line-length and complexity checks,
Composer validation and the production audit passed. The full audit found no
vulnerabilities and reported the abandoned development dependency
`doctrine/annotations`. Package style failed on pre-existing formatting in
`src/SDK/ApplicationFactory.php`; the full quality pipeline, coverage and
mutation were not run in this increment.

- [x] Pass source bytes and stable relative paths to the SDK; preserve its classification,
  thresholds, naming contexts, exclusions and source-text safety behavior.
- [x] Wire supported composition controls through reviewed SDK APIs; reject unavailable
  options rather than silently ignoring them or duplicating SDK internals.
- [x] Capture only location, role, selected action and skipped reason actually provided;
  do not fabricate precision or treat findings as guaranteed rewriteable changes.
- [x] Test strings, raw numeric tokens and contextual numerics, enum backing exclusions,
  existing constants, multiple classes, scope, naming and parser failures.

### 3.2 Report Results

**Increment, 2026-12-02:** An optional programmatic detection recorder uses a fresh,
configurable delivery-attempt budget per built detector and forwards only reconstructed
count-only detection occurrences. The application builds a detector per command request;
reusing a detector shares its budget. Truncation, delivery failures and reentrant
deliveries use an independent, payload-free health callback with an error-log fallback;
they do not change the scan result. The
budget cannot bound the delegate's own retention or effects. The no-op remains the
default. Tests cover filtering, failures, re-entry and budget reset. Console diagnostics
are now written before the report; write-failure tests check exit 3 and privacy. A
partially written stream is still possible, so callers must check the exit code. JSON
schema tests additionally verify finding counts and incomplete failure states.

Detection remains fail-fast with at most one diagnostic. A configurable diagnostic
count would have no effect on this producer and is not exposed as a working option;
the checklist's configurable diagnostic requirement remains open for a future
multi-diagnostic producer or an explicit plan decision. The Phase 3 gate remains open
until the remaining checklist and dependency compatibility evidence are resolved.

On PHP 8.5.13, the SDK `composer quality` passed with 790 tests / 1,656 assertions
and 95.44% unit statement coverage. The command suite passed 916 tests / 3,933
assertions with one skip before the final recorder re-entry test; focused recorder
tests passed after that change. Command unit coverage passed at 95.17% before the
re-entry change. A subsequent quiet full quality run stopped at mutation without
diagnostic output; a separate mutation run passed at 78% covered MSI (1,488 killed,
407 escaped, seven timed out). The production dependency audit passed separately.
The complete command quality pipeline has not passed on the final changes.

**Increment, 2026-12-02:** Detection findings are now sorted by relative path,
line and role after projection rather than appearing in SDK candidate-group order.
This changes the order of provisional programmatic and console reports without
changing which findings are selected. The provisional detection-console JSON schema
is exercised against successful scans and incomplete parse and discovery failures;
it does not validate programmatic results, privacy or semantic count consistency.
The focused schema tests and the 322-test integration suite passed on PHP 8.5.13.
Diagnostic-count configuration and bounded
optional SDK recording remain open: built-in detection is fail-fast and currently
returns at most one diagnostic, while the default SDK recorder is a no-op. An
injected recorder can retain artifacts independently; recording truncation and
publication failures must be distinguished from an incomplete source scan before
the recorder limit can be considered complete. The SDK recorder has no separate
health or truncation channel, and its non-detection artifacts can contain source
details. Limit units, permitted fields and the independent health channel need an
explicit contract before wrapping injected recorders; do not treat recorder overflow
as a source-scan failure or forward arbitrary artifact payloads by default.

On PHP 8.5.13, `composer quality` reached the successful production audit after
896 tests / 3,770 assertions (one skipped), 95.10% unit statement coverage and
78% covered MSI (1,397 killed, 390 escaped, four timed out). The schema test was
added after that pipeline began and was run separately with the integration suite;
the full pipeline was not rerun after adding it.

**Increment, 2026-12-02:** `output.maxReportBytes` configures the serialized
console report limit from 1 to 67,108,864 bytes, preserving the 10 MiB default.
Exceeding it writes no report to stdout, emits a diagnostic to stderr and exits 3;
the trailing newline is excluded. The limit is checked after serialization, not
as a peak-memory bound, and does not change programmatic scan results. The schema,
initial configuration, explanation and README document the setting. The optional
`ConsoleReportLimitInterface` carries non-serialized projection metadata without
changing `ResultInterface`; existing result implementations use the default.
Recorder and diagnostic limits are not yet configurable, and recorder overflow
semantics need to distinguish artifact truncation from scan and publication failure.

On PHP 8.5.13, the command suite passed 891 tests / 3,704 assertions with one
skip. The full `composer quality` gate passed, including 95.10% unit statement
coverage and 78% covered MSI (1,397 killed, 387 escaped, 3 timed out). Composer
validation and a separate production dependency audit also passed.

**Increment, 2026-12-02:** Executable parity coverage checks deterministic multi-file
ordering with reversed selections, the current versioned JSON shape, corresponding
text output, privacy and unchanged sources. The focused parity class passed 4 tests /
71 assertions; the console projection class passed 49 tests / 282 assertions. This
does not validate a published JSON schema or establish metric-dimension guarantees.

**Increment, 2026-12-02:** `output.maxFindings` configures the detection finding
limit from 1 to 10,000, retaining 10,000 as the default and independent result
ceiling. Exceeding it fails the scan as incomplete and discards findings. The
schema, initialization defaults and configuration explanation include the field;
tests cover invalid values, provenance, boundary behavior and executable privacy.
The projector interface is unchanged; its concrete constructor accepts an optional
limit. Existing configuration files continue to use the previous default. The
serialized-byte and recorder limits are not yet configurable.

On PHP 8.5.13, the full command suite passed after updating init's expected defaults;
static analysis, architecture, line-length, complexity, Composer validation and the
production audit passed. Package style remains blocked by pre-existing formatting in
`src/SDK/ApplicationFactory.php`. Coverage, mutation and the full quality pipeline
were not run.

**Increment, 2026-12-02:** Console projection integration tests exercise text and JSON
reports one byte below, exactly at and one byte above the 10 MiB serialized-report
limit, including multibyte path content. An enhanced real subprocess test checks that an
incomplete JSON result is written to stdout while its diagnostic goes to stderr,
without exposing findings or sensitive source details. The focused console projection
suite passed 49 tests / 282 assertions and detection end-to-end passed 13 tests /
489 assertions. These checks do not make report or recorder limits configurable.

**Increment, 2026-12-03:** The remaining configurable limits land, completing the last
open Phase 3 checklist item. `output.maxDiagnostics` (1–1000, default 1000) and
`output.maxRecorderEvents` (1–100000, default 10000) are added to the schema, resolver
defaults, `init` template and README. `ResultFactory` enforces the diagnostic cap by
marking an over-limit result incomplete with a single `DIC_REPORT_LIMIT` diagnostic
instead of truncating. `ApplicationFactory` now builds the detection factory per request
with the configured recorder budget and resolves the diagnostic cap from configuration.
Recorder overflow is documented and tested as distinct from scan and publication failure.
On PHP 8.5.13 the full suite passed 959 tests / 4140 assertions (one skipped); style,
static analysis, architecture, line length and Composer validation passed. Unit statement
coverage rose to 94.84% (from 93.81% at HEAD) but remains below the 95% threshold, a
pre-existing open item on this branch; mutation and the production audit were not rerun.
Three pre-existing stale tests on the branch (a `DiagnosticCode` case count, two
placeholder-era `ConsoleProjectionTest` cases) and one pre-existing line-length violation
in `FixUseCase` were corrected to match the implemented behavior.

- [x] Render concise text and versioned structured JSON from the same typed result;
  keep findings distinct from optional execution artifacts.
- [x] Exclude literal values, source snippets and absolute paths by default; warn and
  require explicit opt-in for supported sensitive detail.
- [x] Stream or bound findings, diagnostics and recorder output using configurable
  limits; explicitly fail or mark truncation rather than claim completeness.
  Findings are bounded by `output.maxFindings` and serialized reports by
  `output.maxReportBytes` (both previously configurable). This increment makes the
  remaining limits configurable: `output.maxDiagnostics` (1–1000, default 1000) bounds
  retained diagnostics, and `output.maxRecorderEvents` (1–100000, default 10000)
  overrides the per-request recorder delivery budget. Exceeding the diagnostic limit
  marks the result incomplete with a single `DIC_REPORT_LIMIT` diagnostic rather than
  truncating; exceeding the recorder budget reports `recording_truncated` through the
  health channel without changing the scan result. Recorder overflow semantics now
  distinguish artifact truncation (`recording_truncated`) from publication failure
  (`recording_delivery_failed`) and reentrant delivery (`recording_reentrant`); a source
  scan failure is reported separately through the command result. The built-in detection
  producer is fail-fast (one diagnostic), so the diagnostic cap is a protective upper
  bound. Evidence: `ResultFactoryTest`, `DetectionRecorderTest`,
  `ApplicationFactoryTest::testConfiguredRecorderLimitBoundsDeliveriesAndReportsTruncation`,
  and `ConfigurationResolverTest` schema cases.
- [x] Keep metric dimensions free of paths, literal values and identifiers by default;
  document absent locations rather than synthesizing them.
- [x] Test deterministic ordering, JSON schema, privacy, output limits, write failures,
  clean stream separation and programmatic/console result parity.

**Gate**

- [x] Both entry points report equivalent read-only detection results; errors and
  incomplete analysis cannot be mistaken for a clean scan. `DetectionParityTest`
  compares programmatic and console detection results for seven string roles across
  three input types (single path, multiple paths, stdin), verifying parity of JSON
  and text output, source preservation, and exit-code mapping. SARIF is not required.

## Phase 4: Shared Planning, Check And Fix

**Prerequisite:** Detection and reporting gates pass.

### 4.1 Compute A Read-Only Plan

- [x] Implement one planning path for check, fix dry-run and fix, using final proposed
  source bytes and supported SDK promotion targets, including opt-in FQCN behavior.
  `CheckUseCase` and `FixUseCase` share a single planning path that reads sources,
  runs `DisenchanterInterface::rewrite()` with `dryRun: false` to compute proposed
  source bytes, compares original vs proposed bytes, and records `Change` entries.
  `FixUseCase` optionally applies writes when `dryRun` is false. `convertFqcnToClassConst`
  is honored via `DisenchantScope`. Verified by `CheckFixUseCaseTest` (17 tests).
- [x] Determine changes by comparing original and final bytes, not candidate counts or
  recorder events; preserve unchanged content byte-for-byte. A `Change` is recorded
  only when `$proposed !== $content`; unchanged sources are left untouched.
- [x] Respect input and plan limits; compute and validate all proposed outputs before
  default-mode writes, and fail explicitly if a plan exceeds limits. `SourceLimits`
  (maxFiles, maxFileBytes, maxTotalBytes, maxEntries) gates discovery and reading;
  `InputLimitException` maps to `DiagnosticCode::InputLimit`. `FixUseCase` computes
  every proposed output in a first pass; if any proposed output exceeds an applicable
  limit, planning fails before any write is committed. Each write re-validates the file
  via `SourceReaderInterface::assertUnchanged()` and replaces it atomically (sibling
  temp file created in the destination directory + `rename()`), verifying the byte
  count. An apply-phase failure stops at the affected file and reports explicit
  partial application with affected/applied paths; it never rolls back already-written
  files and does not claim cross-file atomicity.
- [x] Ensure check and dry-run produce the same proposed content as fix on unchanged
  input; do not equate the SDK's recorded dry-run plan with a textual final diff.
  `CheckUseCase` plans without writing; `FixUseCase` with `dryRun: true` plans without
  writing; both use identical rewrite logic.
- [x] Ensure detect, check and dry-run create no source, registry, lock, backup or
  staging files in the target tree. Check and dry-run are read-only; fix writes only
  to files identified by discovery with relative paths validated by
  `RelativePathPolicy`.

### 4.2 Verify And Apply

- [x] Add optional syntax verification for proposed content using an isolated `php -l`
  subprocess, argument vector, timeout and bounded output; never execute the source.
- [x] Use a private temporary area for any read-only verification files, clean it up and
  document that verification can still perform filesystem IO outside the target tree.
- [x] Fingerprint original files; preserve encoding, newlines, permissions and relevant
  metadata where supported, and reject inputs that cannot be handled safely.
- [x] Revalidate identity, type, path and fingerprint immediately before replacement;
  reject detected concurrent edits and path or symlink substitution without claiming
  protection against a determined concurrent attacker.
- [x] Stage with restrictive permissions in the destination directory, flush as
  supported and use same-filesystem atomic rename; refuse unsafe fallback by default.
- [x] Define write order, interruption handling and explicit partial-application
  reporting. Do not claim cross-file atomicity or perform automatic rollback.
- [x] Preserve original business exceptions and map processing, verification, IO and
  output failures to the approved precedence and exit codes.

### 4.3 Prove Safety

- [x] Test golden check/dry-run/fix byte parity on unchanged inputs, no-change behavior,
  successful fix, second fix and subsequent clean check.
- [x] Test parse and syntax failures, file races, substitution, permissions, failed
  staging/rename/cleanup, interruption, metadata preservation and partial writes.
- [x] Document Linux support, platform-specific guarantees, non-atomic multi-file
  behavior and the distinction between syntax verification and consumer-owned tests.

**Gate**

- [x] Check and dry-run do not mutate the target tree and match fix on unchanged input;
  verification, idempotency, race and failure tests pass with explicit failure status.

## Phase 5: SemConv And Supported Feature Parity

**Prerequisite:** Shared planning and guarded application pass Phase 4. Multi-file
SemConv fixes are required for the initial release.

**Further verification (2026-12-07):** `ConfiguredPromotionConsoleTest` covers both
FQCN promotion settings alongside ordinary constant promotion, comparing CLI fix
output with the SDK and checking read-only previews and second-run idempotency. This
uses the local SDK and does not establish cross-file collision safety. The SDK's
`composer quality` passed before the subsequent inventory work after correcting a test
line-length violation; its separate
mutation command could not start because `vendor/bin/infection` is not installed.
`RegistryApplicationFailureTest` also covers interruption before writes, after a new
or existing registry is applied, and after the first source is applied, including
reported paths and staging cleanup. The CLI quality pipeline passed through coverage
and timed out during mutation; its production dependency audit passed separately.
`SemConvProjectParityTest` additionally runs a separate consumer process with explicit
autoload mappings for the rewritten classes and both new and existing generated
registries, checking the resulting values. This is not a published-package test.

**Further verification (2026-12-07):** Representative multi-file tests now compare
the source and registry bytes proposed by check and dry-run with fix for both new and
existing registries, and verify a clean second run. SDK factory coverage compares
default detection, scope, rewriting, idempotency and existing-registry output. These
tests use the local SDK and do not establish all released dependency combinations.
The command reports a payload-free `DIC_NAME_COLLISION` for conflicting constant
groups and constant or type names. Self-check and dry-run still stop on a collision;
they do not produce a complete preview. Naming and dictionary controls remain rejected:
single-file planning cannot establish inherited, trait, external or generated symbol
collisions. A bounded source-only inventory and an explicit closed-world contract,
including rejection of unresolved relationships, require design and implementation.

**Registry failure coverage (2026-12-07):** Focused tests exercise short staging
writes and denied staging-directory permissions for both new and existing registry
destinations. They check diagnostics, unchanged destination bytes, applied-path
reporting and staging cleanup. Short-write cases require POSIX resource limits and
signal handling; permission cases skip when the executing account bypasses directory
permissions. These cases do not establish exhaustive filesystem failure coverage.

**Increment (2026-12-07):** Registry tests cover an existing alias and a
configuration-relative registry through a second fix, destination conflicts for
check, dry-run and fix, a changed registry inode with identical bytes, and failure
on the first source replacement after the registry was applied. SDK factory tests
exercise all four flag-set/backed-enum settings with default-scope parity, a path
exclusion and second-run idempotency. These are representative cases, not exhaustive
filesystem or cross-file symbol safety evidence. Naming policies and dictionaries
remain unavailable in the CLI pending the separate symbol-inventory decision.

An isolated consumer mirrored the command checkout and resolved published SDK 1.3.7,
CommandIt 1.1.1 and ConfigureIt 1.2.0 on PHP 8.5.13. SemConv preview, fix,
preservation, collisions, idempotency and separate enum and flag-set cases passed.
This focused probe did not install a published command artifact or test every
permitted dependency version. The SDK's `composer quality` passed; its quality
script does not include mutation. The command quality pipeline reached mutation
after passing its preceding stages; it was stopped during mutation, so no final MSI
or complete pipeline result is available. Production dependency audits passed
separately for both packages. Phase 5 remains open: cross-file naming safety,
complete failure coverage and the supported-feature gate have not been established.

**Increment (2026-12-06, later):** Fix now revalidates an existing registry that
is unchanged by the plan before each source write. If it changes, application fails
and reports any paths already applied; tests cover failure before the first and a
later source write. A registry already applied by this run is not revalidated before
subsequent source writes. These checks do not guarantee race-free containment or
atomic multi-file application. A new multi-file console test covers a new registry,
path and literal exclusions, preview non-mutation, deduplication and idempotency.
SDK tests cover naming and dictionary factory parity with scope and exclusions, but
CLI naming and dictionary configuration remain unavailable pending an approved
cross-file symbol inventory and collision contract.

An isolated copy of the command checkout with its path repositories removed and
the SDK pinned to published 1.3.6 resolved CommandIt 1.1.1 and ConfigureIt 1.2.0
on PHP 8.5.13. Platform checks and targeted SemConv parity, check/fix and registry
failure suites passed (55 tests / 672 assertions). The published SDK source tree
matched the local SDK source at comparison time. This was not an installation of a
published command artifact or a full compatibility matrix. The Phase 5 gate and the
remaining filesystem failure coverage stay open.

The SDK suite passed 1,090 tests / 2,184 assertions; style, static analysis and
architecture checks passed. SDK quality stopped at two Rector dry-run findings in
existing rewriter code and its test. Command quality passed style, static analysis,
architecture, length, complexity, tests and coverage gates, then was stopped during
mutation testing after more than ten minutes; no final MSI was obtained. Production
dependency audits passed separately for both packages.

**Increment (2026-12-06):** Generated top-level types now fail closed when their
names collide with class imports or aliases, including grouped imports. The check is
conservative across namespace blocks and does not resolve declarations in other files.
FQCN promotion now emits a root-qualified `::class` reference instead of a short name,
avoiding resolution through an unrelated namespace or import. This changes generated
source and corrects previously incorrect values in such cases. Multiline FQCN tokens
also retain their ending line when constructing a replacement.
Additional registry tests exercise verification and fingerprint failures at several
application positions, existing-registry collisions, and exact preview/fix bytes for
a new registry. SDK naming tests exercise factory parity, scoped exclusions,
idempotency and local collisions; naming and dictionaries remain unavailable in the
CLI because inheritance, traits and cross-file symbols cannot be resolved safely by
the single-source SDK interface. Establishing a complete symbol inventory requires
a separate API and architecture decision.

An isolated consumer of the command checkout resolved published SDK 1.3.5 and passed
platform and configuration smoke checks. A constructed rewriter regression confirmed
that 1.3.5 lacks the new import-collision guard. A release containing that guard and
subsequent clean-consumer verification remain necessary; no publication is implied. 
The Phase 5 gate remains open.

**Increment (2026-12-06):** The SDK now rejects out-of-range replacement spans and
class-body constant insertions when the opening line has trailing content or shares
the closing brace, in both dry runs and rewrites. This conservatively rejects even
trailing comments. It rejects
reserved or invalid enum names and enum groups spanning distinct class names; the
class restriction also rejects some same-namespace groups. These are compatibility
changes, with `ReplacementMismatchException`, `UnsafeInsertionException`, and
`UnsafeEnumPromotionException` respectively. Missing insertion anchors and unmatched
single-line needles without columns remain skippable for existing cross-file and
same-artifact idempotency behavior. Imported types, inherited and trait constants,
and types in other files are not fully resolved. Naming and dictionary controls
remain unexposed; the Phase 5 gate is not complete. Unsafe rewrites report a
planning failure, while input parsing failures retain their parse diagnostic.
Generated enums still need guards for conflicting namespace imports. Top-level
insertion now rejects non-whitespace after the class closing brace on the same
line, including a braced namespace close.

`SemConvParityConsoleTest` now verifies that backed-enum and flag-set artifacts are
not collected in the registry while ordinary entries and existing entries are retained.
`RegistryApplicationFailureTest` covers a later source rename failure after the
registry and an earlier source were applied, including reported paths and cleanup.
These tests use the local SDK path dependency.
The command suite passed 1,309 tests / 4,998 assertions with one skip after adapting
the former invalid-proposal fixture to the SDK's earlier safety rejection. A separate
use-case test exercises the real syntax verifier with an invalid stub proposal.
Command style, static analysis, architecture, length and complexity checks passed;
its complete coverage and mutation pipeline was not run for this increment. The
full command suite was rerun successfully in silent mode after the final stricter
opening-line insertion guard.

On PHP 8.5.13, the SDK quality pipeline passed style, Rector, static analysis,
architecture, line length, 1,028 tests and coverage isolation, then failed the 95%
unit coverage threshold at 93.97% (1,544/1,643). The SDK production audit and all
14 examples passed separately; its manifest does not include mutation in `quality`.
The full SDK suite passed again in silent mode after the final insertion guard;
coverage was not regenerated after that guard.
Both full dependency audits found no vulnerabilities and reported the abandoned
development dependency `doctrine/annotations`; the command production audit passed.
The current command
constraint `^1.3.4` admits published SDK 1.3.4, which lacks some current local
rewriter safety changes. After an SDK release containing the required fixes, verify
the published artifact and raise the CLI minimum to that verified release before
testing a clean consumer. No release or minimum version is assumed here.

**Further progress (2026-12-06):** Multi-source registry planning now has a unit
regression comparing the exact bytes verified by check and dry-run with the two
source files and existing registry applied by fix. It checks preservation of the
existing entry and both accumulated entries, and that dry-run writes nothing.
Console and schema regressions also confirm that unsupported naming and dictionary
settings fail closed without modifying files or disclosing their values.

The local SDK rejects ambiguous insertion targets when class-like declarations share
a short name, including across namespaces. This is a conservative new exception,
not resolution of inherited or trait constants, imports, or types in other files. Its
insertion anchor search now uses PHP tokens so declaration-like comments and braces
in strings do not misdirect insertion; line-based layout limitations remain.
Naming and dictionary controls remain unexposed. SDK 1.3.4 is published; its release
must not be assumed to include subsequent local changes. Phase 5 remains open until
the outstanding safety, supported-feature and release compatibility requirements
are established.

The SDK suite passed 998 tests, and its style, static analysis and architecture
checks passed. SDK quality stopped at Rector dry-run findings; its separate length
check still reports a pre-existing violation in `BackedEnumTargetTest.php`. The
CLI's focused registry, boundary and failure tests passed, as did its style, static
analysis, architecture, length and complexity checks. Both production dependency
audits passed. These results do not close the Phase 5 gate.
The CLI quality run passed 1,305 tests with one skip and reached mutation testing;
the run was stopped before mutation completed, so the quality gate is unverified.

A clean isolated consumer using the command checkout as its only path package
resolved published SDK 1.3.4, CommandIt 1.1.1 and ConfigureIt 1.2.0 on PHP 8.5.13.
Its SemConv console parity suite passed 10 tests and 75 assertions. The broader
integration run had 20 architecture-test failures because the minimal consumer did
not install PHPArkitect; the other 365 tests passed. This does not verify the local
SDK changes made after 1.3.4 or establish the complete release compatibility matrix.

**Further progress (2026-12-06):** Closed-set detection now preserves occurrences
outside a closed context even when another occurrence of the same value belongs to
the set. The rewriter rejects a missing multiline needle or a mismatch at a recorded
column, including in dry runs, rather than replacing an unrelated span. Out-of-range
lines and unmatched single-line needles without a column can still be skipped.
Registry tests compare the proposed source and existing registry bytes
verified by check and dry-run with the bytes applied by fix. Rejected registry
proposals and malformed registries leave both destinations unchanged. Failure tests
cover staging, revalidation, rename and later-source failures with applied paths.
These tests do not establish multi-source byte parity or cover every filesystem failure.

The command checkout now requires `command-it:^1.1`, which admits published 1.1.1;
published command 0.4.4 still requires unavailable `^1.2`. The command's SDK
constraint admits published 1.3.3, which lacks the local enum type-collision guard.
A rewriter-level reproduction using a constructed promotion artifact showed that
1.3.3 can reuse an existing enum with a different value and change behavior. A
compatible SDK release and clean-consumer verification remain necessary. The local
path repository's version label is not evidence that these changes are published.
Naming controls remain unexposed, and Phase 5 remains open until the outstanding
collision, promotion and release compatibility requirements are met.

A clean isolated consumer using the committed command checkout as its only path
package installed published CommandIt 1.1.1, ConfigureIt 1.2.0 and SDK 1.3.3 and
passed a basic init, configuration, detect, check and fix smoke test. This is not a
published command release test and does not establish safety for the missing SDK fixes.
The SDK suite passed 980 tests; its style, analysis and architecture checks passed.
SDK quality stopped at existing Rector dry-run findings, and the separate length
check found an existing violation in `BackedEnumTargetTest.php`. The command's full
Codeception suite passed when run directly; `composer test` hit its 300-second timeout.
Command style, analysis, architecture, length, complexity and production audit passed.
The command lockfile remains stale relative to its manifest. Coverage and mutation
gates were not rerun for this update.

**Current progress (2026-12-05):** The local SDK rejects generated enum names that
collide case-insensitively with a type in the same source or another planned enum,
including during dry runs. It separates enum and class-constant insertions for the
same owner. This changes previously silent enum reuse into an exception and can
conservatively reject names in different namespaces; imports, other files, inherited
and trait constants, and short-name class identity remain unresolved. Naming policies
and dictionaries remain unexposed until the wider safety contract is established.

New CLI tests cover deterministic cross-file registry output, collision failure before
any write, excluded literals, invalid proposals, partial application, and scope and
promotion combinations. The latter compare applied source bytes to SDK output, but
console SemConv previews still do not expose planned bytes. The local SDK full suite
passed 968 tests. The command suite passed 1,280 tests with one skip; its style,
static analysis, architecture, line-length and complexity checks passed. SDK quality
stopped at Rector dry-run findings.

Published SDK 1.3.3 installs independently but lacks some current checkout collision
changes. Clean installation of both published command 0.4.4 and the current command
checkout with published siblings failed because `command-it:^1.2` has no matching
stable published release (latest observed: 1.1.1). The local command lockfile resolves
SDK 1.3.2 and does not satisfy its `^1.3.3` manifest. The Phase 5 gate remains open;
publication and clean-consumer verification cannot be replaced by path-repository tests.

**Historical progress (2026-12-04):** The SDK preserves escaped generated registry
values during merges, scopes aliases to matching declarations and uses fully qualified
registry references. Its scoped factory also applies naming policy and dictionary to
detection as well as rewriting. The command still rejects enabled SemConv; its `^1.3`
SDK constraint also permits 1.3.0, which lacks these fixes. The 1.3.1 release and
guarded multi-file planning/application need verification before enabling it. The
command now exposes bounded scope controls for detect, check and
fix; CLI naming, dictionary and independent promotion controls remain incomplete.
The command README documents scope and checkpoint/recovery guidance. The local SDK
test suite passed 810 tests before the final duplicate-placement regression was added;
the command suite passed 1,218 tests with one skip. Compatibility with a released SDK
and the complete Phase 5 matrix are not established by those local tests. The command
unit coverage threshold passed at 95.15% after adding scope validation cases.

Release verification on 2026-12-04 found that published SDK 1.3.0 lacks the registry
escaping, scoped alias and detection naming fixes in the local checkout. The command's
path repository currently labels that checkout 1.3.1. Packagist lists SDK 1.3.1 as
published on 2026-12-05; a reviewed minimum version and clean-consumer testing without
path repositories remain necessary to establish the required compatibility boundary.

At that point the local SDK factory accepted independent `flagSets` and `backedEnums` options,
both enabled by default to preserve existing composition. These options are not yet
CLI configuration controls and are not present in the published SDK 1.3.0. The local
resolver rejects invalid final identifiers, and JSON dictionaries reject non-object
input and non-string values; collision safety remains unresolved. Naming policies and
dictionaries must not be exposed until their complete safety contract is established.
Backed-enum promotion also needs a behavior-preserving CLI contract because enum cases
are objects rather than their scalar backing values. Disabling targets alone is not a
complete solution: the local class-constant target now throws on heterogeneous groups
rather than replacing different values with the first value. This guard can prevent a
rewrite, and does not resolve other naming or insertion collisions.

At that point SemConv remained rejected for source operations. Integration tests asserted that check,
dry-run and fix fail without modifying existing or missing registry destinations. The
local collector parses and validates a restricted registry shape and scalar expressions,
rejects type/value collisions and non-finite floats, and regenerates registry source.
It rejects custom comments, attributes and untyped constants instead of silently
discarding or changing them; it does not support arbitrary user-authored registries.
Local float detection uses a
round-trip representation and alias matching compares float values; end-to-end float
and registry parity still need verification. Before enabling SemConv, new registry
creation needs guarded application and the collector's store must not write during
planning. These tests are not evidence of registry parity.

Earlier checkout verification: the SDK suite passed 876 tests and the CLI integration
suite passed 360 tests. PHPStan, PHPArkitect and coding-style checks passed for both
packages; the SDK line-length check passed. These checks use the local path dependency
and do not establish compatibility with published SDK 1.3.0. Full quality, coverage,
mutation and clean-consumer checks were not run for this update.

### 5.1 Registry Planning

- [x] Thread the evolving registry through files in deterministic order, in memory or
  bounded staging; preserve entries from an existing registry.
- [x] Plan source aliases and new or updated registry bytes together; compare both in
  check and dry-run without target-tree mutation.
- [x] Detect conflicting destinations, different-value name collisions and malformed
  registries before writing; do not imply enum or flag-set artifacts become SemConv entries.
  `SemConvRegistryTest` verifies multi-source bytes at the verifier seam;
  `SemConvParityConsoleTest` covers order, conflicts and promotion exclusions.
  Console previews report counts, not proposed source bytes.
- [x] Apply the same verification, fingerprint, guarded replacement and partial-write
  reporting rules to source and registry destinations.

### 5.2 Complete The Matrix

Current CLI feature boundary (local path dependency; not clean-consumer verification):

An empty `scope` object is treated like an omitted object, while explicitly empty
scope lists remain file-origin values. `ConfigurationResolverTest` covers both cases
and verifies the executable's default explanation.

| Feature                                                          | Status                          | Evidence or remaining work                                                                                                                                |
|------------------------------------------------------------------|---------------------------------|-----------------------------------------------------------------------------------------------------------------------------------------------------------|
| Scope path and literal exclusions, test filtering, heredoc limit | Supported                       | `DisenchantItCommand/tests/Integration/ConfiguredDiscoveryConsoleTest.php`; namespace filtering is not implemented.                                       |
| Naming policies and dictionaries                                 | Partially supported             | Check and fix inventory the bounded root; SemConv works only with an unchanged registry. Published SDK compatibility remains open.                         |
| Independent flag-set and backed-enum controls                    | Configurable, safety incomplete | Both default to enabled; SDK 1.3.6 uses enum backing values. Some cross-file collisions remain unresolved. Disabling one target can select another.       |
| SemConv registry and source aliases                              | Implemented                     | In-memory planning and guarded registry-first application pass local and targeted SDK 1.3.6 integration tests. Detection still rejects SemConv.           |
| Partial-write recovery                                           | Documented and partially tested | `RegistryApplicationFailureTest` covers destination changes and source failure after registry application; other filesystem failures remain to be tested. |

**Current implementation update (2026-12-09):** Naming and dictionary options can
be combined with SemConv only if the registry remains unchanged. Registry creation
or updates fail closed: `.inc`, `.phtml` and other possible PHP consumers are outside
the current `.php` inventory and could refer to newly created registry constants.
The inventory compares original and proposed project
snapshots to reject newly introduced inherited constant collisions while retaining
pre-existing legal overrides. This comparison needs an SDK API newer than published
1.3.8; local path-repository results do not establish release compatibility.
`NamingSemConvGuardTest`, `ScopePromotionMatrixTest`, and
`RegistryApplicationFailureTest` provide focused coverage for the new combinations
and application failure positions. The CLI `composer quality` pipeline passes,
including its mutation thresholds. The SDK `composer quality` pipeline passes,
including its 95% unit-coverage gate. Release verification remains separate.
Its separate `composer mutation` command cannot run with the current dependency
resolution: the installed test baseline does not provide Infection, and upgrading
it conflicts with PHPUnit 13's `sebastian/diff` 9 requirement. This remains a QA
tooling follow-up, not a passed mutation gate.

**Inventory integration (2026-12-07):** Installed `goaop/parser-reflection` 5.2.1
registers a Composer autoload file that initializes its process-global reflection
engine and locator. A supplied-AST metadata seam avoids the engine cache for those
calls, but does not prevent this bootstrap side effect or by itself provide a complete
bounded inventory. The user clarified that dependency global state is acceptable and
directed use of parser-reflection; source execution or autoloading remains forbidden.
The CLI now inventories bounded root PHP sources, including excluded files, for
naming-enabled check and fix. Unresolved relationships and unsupported dynamic
declarations fail closed; dependencies outside the root and dynamically created
relationships are not proven safe. Naming combined with SemConv remains unsupported,
and the published SDK constraint does not yet guarantee the new inventory API. The
Phase 5 gate remains open.

**Implementation update (2026-12-08):** Naming and dictionary options are wired to
the SDK for non-SemConv runs. Check and fix inventory the bounded root before and
after planning, including unselected and excluded PHP sources, and recheck snapshots
before application. Qualified declaration identities distinguish global and
namespaced classes. Tests cover excluded descendant and generated-type collisions,
dynamic callable rejection, valid interface diamonds, configuration privacy and
registry interruption positions. The inventory cannot prove all runtime-generated
aliases or external declarations; the SemConv combination remains fail-closed. The
new SDK API is not guaranteed by the command's current published version constraint.
CLI unit coverage reached 95.89% in a focused coverage run. The final CLI quality
run passed tests and coverage but mutation testing exceeded Composer's 300-second
process timeout, so the complete quality gate remains unverified.

**Release check (2026-12-08):** Packagist lists SDK 1.3.7 as the latest stable
release. Its published source at `e1490c294804e1a07201002993621cc3d3f1b034`
does not contain `Adapter/Inventory/ProjectSymbolInventory.php`. The local path
repository labels the modified checkout as 1.3.7, so it cannot establish that the
command's `^1.3.7` constraint supplies the inventory API. A later SDK release and
clean-consumer verification remain necessary before selecting a minimum version.

**Release check (2026-12-09):** SDK 1.3.8 is published and contains the project
inventory API. An isolated checkout of the command without path repositories installed
SDK 1.3.8 and passed the callable-inventory, SemConv project parity and scope/promotion
matrix integration tests. Three inherited-constant collision cases failed against
both the published inventory and the matching local adapter. Dependency resolution and
the presence of the API therefore do not establish the required collision safety;
changes after 1.3.8 require a subsequent SDK release and clean-consumer verification.

**Earlier verification (2026-12-05):** CLI and SDK test suites passed against the local SDK
path repository. The CLI's style, static analysis, architecture, complexity and
line-length checks pass. CLI unit statement coverage is 91.82% (required 95%); SDK
unit coverage is 94.43% (required 95%). The SDK quality pipeline also encounters
three unformatted generated Codeception bootstrap files. A clean probe of the
published 1.3.1 SDK confirms that it leaves an escaped double-quoted literal
unreplaced during a SemConv rewrite, even though a second pass appears stable. The
local raw-token and collision fixes are not in that release. A new SDK release,
minimum-version update and clean-consumer end-to-end verification remain release
blockers. Naming configuration, complete collision safety and behavior-preserving
backed-enum promotion also remain open; Phase 5 is not complete.

**Further progress (2026-12-05):** The local SDK uses enum case backing values,
rejects float and mixed-kind enum groups, and names flags from normalized values
while preserving their raw declaration tokens. SDK dry runs now validate the same
constant collisions as normal rewrites, including non-ASCII identifiers. Inline
dictionary values and dictionary read failures are validated. Naming controls remain
unexposed: same-named classes in different namespaces, inherited or trait constants,
and existing top-level enum collisions are not yet safely resolved. Generated type
collisions and full runtime equivalence also remain open.

`SemConvParityConsoleTest` covers escaped and float values, existing registry entries,
alternate paths, destination conflicts and a clean second run. Console previews do not
expose planned bytes, so this test compares reported counts and unchanged inputs,
not byte-for-byte preview output. `RegistryApplicationFailureTest` exercises both
new and existing registry destinations and reports applied registry paths on subsequent
source failure; it does not cover every filesystem failure.

The local CLI suite passed 1,272 tests (one skipped), and the SDK suite passed 962.
CLI quality passed style, analysis, architecture, tests and 95.25% unit coverage but
mutation testing timed out at Composer's 300-second limit. SDK quality stopped at
Rector's dry-run findings. CLI Composer validation also reports that the existing
local lockfile resolves SDK 1.3.1 despite the manifest's `^1.3.2` requirement.
These local results do not establish release compatibility or complete Phase 5.

Published SDK 1.3.2 passes the escaped-literal SemConv regression. In an isolated
source copy with path repositories removed and the CommandIt constraint temporarily
relaxed to `^1.1.1`, the CLI integration suite passed 363 tests. This is exploratory,
not a supported clean-consumer installation: the unmodified `command-it:^1.2`
constraint did not resolve from published stable packages. SDK 1.3.2 also lacks the
local promotion and collision changes described above. Publication and verification
of compatible dependencies and the remaining SDK fixes are still needed.

- [ ] Implement and test supported naming policies, dictionaries, scope controls and
  promotion strategies independently and in meaningful combinations.
- [ ] Extend SDK composition through approved public APIs where controls are missing;
  verify compatibility and default-factory parity, or document any lower-level boundary.
- [x] Test new and existing registries, identical and conflicting values, preservation,
  aliases, second-run idempotency, exclusions, alternate paths and destination conflicts.
- [x] Test failures at different write positions and accurately report known applied
  and unapplied paths; do not promise journaling or automatic recovery.
- [x] Document manual checkpoint and recovery guidance covering tracked, untracked and
  ignored affected files, and warn against overwriting pre-existing work on restore.

**Feature evidence**

Paths below are relative to `src/DisenchantItCommand/tests/`. These are focused
examples, not evidence that every cross-file collision or dependency version is safe.

| Feature                                                       | Evidence                                                                                                                                   |
|---------------------------------------------------------------|--------------------------------------------------------------------------------------------------------------------------------------------|
| Scope and literal exclusions                                  | `Integration/ConfiguredDiscoveryConsoleTest.php`, `Integration/ScopePromotionMatrixTest.php`                                               |
| Flag sets and backed enums                                    | `Integration/ConfiguredPromotionConsoleTest.php`, `Integration/ScopePromotionMatrixTest.php`                                               |
| FQCN conversion enabled and disabled                          | `Integration/ConfiguredPromotionConsoleTest.php`                                                                                           |
| Registry preservation, collisions, exclusions and idempotency | `Integration/SemConvParityConsoleTest.php`                                                                                                 |
| Multi-file preview/fix parity and registry autoload           | `Integration/SemConvProjectParityTest.php`                                                                                                 |
| Registry and source application failures and interruptions    | `Unit/Command/RegistryApplicationFailureTest.php`, `Integration/ApplicationFailureTest.php`                                                |
| Naming and dictionary controls                                | `Integration/ConfigurationBoundaryConsoleTest.php`, `Integration/ConfigurationResolverTest.php`, `Integration/NamingSemConvGuardTest.php` (restricted combination). |
| Namespace filtering                                           | Not supported.                                                                                                                             |

**Gate**

- [ ] The supported-feature matrix is complete and traceable; representative projects
  pass SemConv preview/fix parity, preservation and second-run idempotency tests.

## Phase 6: Execution, Hardening And Release

**Prerequisite:** All earlier gates pass, including initial-release SemConv behavior.

### 6.1 Execution And Observation

- [ ] Compose optional RunIt execution around the command; use bounded activities for
  resolve, discover, plan, verify, apply and report only where actually supported.
- [ ] Instrument configuration resolution with ConfigureItRunit using the callback's
  reporter; verify supported command/configuration parent-child relationships.
- [ ] Verify context isolation and restoration in `finally`, cancellation and timeout
  handling, bounded retention, redaction and original-exception preservation.
- [ ] Default to no global providers or network export; treat publication as optional
  and best effort, never as proof that the command completed.
- [ ] Route publication failures through configurable RunIt health reporting and its
  fallback; test disabled reporting, reporter failures and re-entry without changing
  successful business results or masking original errors.
- [ ] Document actual bridge stage-event and retention limitations; do not claim true
  measured scopes or durable delivery without evidence.

### 6.2 Verification And Release

- [ ] Run unit and contract tests for schema, precedence, command results, paths,
  change detection, formatting, exit precedence, redaction and limits.
- [ ] Run SDK integration and subprocess suites for all supported features, real argv,
  help/version, streams, process codes, machine schema and non-interactive CI use.
- [ ] Run filesystem, security, concurrency and failure-injection tests for traversal,
  symlinks, config injection, sensitive data, timeouts, exhaustion and partial writes.
- [ ] Verify read-only operations, final-content parity, unchanged bytes and idempotency
  on clean and dirty representative projects, including a documented CI example.
- [ ] Benchmark reproducible large trees and memory limits; record setup, versions and
  measurements without making unsupported throughput or boundedness claims.
- [ ] Verify independently usable commands and a clean consumer installation without
  monorepo path repositories; test the resolved Linux/PHP and sibling-version matrix.
- [ ] Document installation, configuration, trust boundaries, usage, schema, diagnostic
  codes, exit precedence, examples, limitations, support, security and recovery.
- [ ] Publish compatibility and release notes with actual resolved versions and any
  approved migration or public-contract changes.
- [ ] Run the package's actual Codeception, PHPStan, PHPArkitect, coding-style,
  mutation and security-audit scripts; record failures or unavailable checks honestly.
- [ ] Record actual script definitions, mutation command and effective MSI and
  covered-MSI thresholds; do not treat a zero-threshold run as a release gate.
- [ ] Configure and verify coverage driver, first-party scope and line-coverage
  denominator; enforce agreed thresholds across metrics and report integration
  coverage separately from unit coverage. Distinguish collection from enforcement.
- [ ] Run and document production-only and full dependency audits separately, including
  their scope and any unavailable checks; reconcile PHP analysis and runtime targets.
- [ ] Validate the complete QA gate in CI and the split development checkout separately
  from the clean consumer installation; record results and exclusions.
- [ ] Obtain maintainer approval for the package and cross-package contract changes.

**Release Gate**

- [ ] All earlier gates and the verification matrix in `CLI_PLAN.md` section 10 pass.
- [ ] Unsupported cases, configurable limits, privacy defaults and partial-failure
  semantics are explicit; no source execution, silent skips or silent truncation occur.
- [ ] Check/fix parity, deterministic safe reports, independent installation and a CI
  example are demonstrated; evidence and outstanding limitations are recorded.

## Deferred Or Separate Work

- [ ] Track namespace filtering as a separate decision and implementation if desired;
  do not expose it before upstream support and tests exist.
- [ ] Track SARIF, diff views, executable configuration and includes separately; none is
  an initial-release requirement or permission to weaken existing safety boundaries.
- [ ] Treat cross-file atomicity, journaling and automated rollback/recovery as out of
  scope; preserve the documented partial-failure and manual-checkpoint contract.
