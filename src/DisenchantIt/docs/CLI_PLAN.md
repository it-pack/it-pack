# DisenchantIt Commands And CLI Plan

Status: implementation underway. This document is an implementation plan, not an API
or release promise. Examples show proposed behavior unless explicitly described as
current. See [CLI_TODOS.md](CLI_TODOS.md) for verified progress; resolve remaining
implementation choices before stabilizing public contracts.

## 1. Purpose And Outcomes

Create an independently installable command package for DisenchantIt that offers both
standalone, programmatically invocable commands and a Symfony Console application via
CommandIt. The same use cases, configuration, results and safety policies must apply
to both entry points. Developers can inspect and fix source locally; CI can check it
without changing the working tree. Cover the full supported DisenchantIt feature
surface, rather than only repeated strings or the simplest rewrite path.

Success means deterministic, explainable results; explicit source and configuration
trust boundaries; no accidental writes; actionable diagnostics; bounded resource
use; compatible independent installation; and tests that demonstrate those properties.
Do not introduce a dependency from DisenchantIt core to RunIt or a console framework.

### Development Tool Trust Model

The command package is intended for `require-dev`, local development and CI, not
deployment to production. Its Composer keywords include `dev` and `static analysis`
to prompt users toward a development dependency; this is a safeguard, not an access
control. It processes a trusted project checkout and is not a filesystem sandbox.
Run untrusted contributions in isolated CI with restricted credentials and permissions.

Use Symfony Finder, an explicit runtime dependency of the command package, for filesystem
traversal behind the discovery adapter rather than maintaining a custom traversal engine.
The adapter and its integration tests are implemented; see the checklist for remaining
work and verification. Finder can select and filter files and provide
relative paths, but does not itself guarantee protection against an adversary changing
paths concurrently. In particular, file symlinks can appear in results without
`followLinks()`, and its sorting methods collect results. Explicitly handle symlinks,
unreadable paths, supported roots, exclusions and bounded resources; do not silently
skip errors or mistake a metadata size check for a bounded content read. Keep analysed
PHP non-executable. Do not claim adversarial race-proof containment.

This decision supersedes the Phase 0 requirement for a reviewed race-safe native
filesystem mechanism as a prerequisite for Phase 2. Normal path validation and
pre-write revalidation remain required to catch unsafe input and ordinary concurrent
edits, but they are not a guarantee against a determined concurrent attacker.
Dogfood the command on its own source: begin with read-only detection, then check and
dry-run before enabling fixes; use it in CI once the corresponding behavior is verified.

### Non-goals

- Executing, requiring or autoloading analysed PHP files, including during discovery,
  detection, preview, rewriting or syntax verification.
- Replacing DisenchantIt's domain decisions with CLI-specific heuristics.
- Treating telemetry as the authoritative command result.
- Claiming cross-file transactional atomicity on a general filesystem.
- Silently enabling executable configuration, remote includes, network access, or
  global OpenTelemetry providers.
- Promising support for capabilities not actually exposed or implemented upstream.

## 2. Evidence And Constraints

Recheck these observations against the target checkout during implementation:

| Area             | Current evidence                                                                                                     | Consequence                                                                                                                                                                                                                       |
|------------------|----------------------------------------------------------------------------------------------------------------------|-----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| SDK              | `src/Contract/DisenchanterInterface.php`, `src/Core/Disenchanter.php`                                                | Caller supplies source text and optional relative path. `detect`, `rewrite` and `rewriteWithSemConv` have different output and dry-run capabilities. No project walker is supplied.                                               |
| Preview          | `rewrite(..., dryRun: true)` returns original text and records a plan; `rewriteWithSemConv` has no dry-run parameter | A recorded plan is not a textual diff. Produce check output by computing proposed content without writing, or add an explicit upstream planning API. Test parity.                                                                 |
| Promotion        | `src/Factory/PromotionTargetFactory.php`                                                                             | Current default composition includes flag-set and backed-enum targets; FQCN `::class` promotion is opt-in. `docs/USER_GUIDE.md` has stale statements. Verify actual support and do not infer it from old prose.                   |
| Scope            | `src/ValueObject/Scope/DisenchantScope.php`, `src/Factory/DetectorFactory.php`                                       | Namespace filtering is not implemented. Relative paths matter for path filtering; default factory does not expose every scope setting.                                                                                            |
| Reports          | `src/Adapter/Reporting/JsonReportRecorder.php`, `SarifRecorder.php`                                                  | Existing artifact recorders retain arrays; current SARIF is not a location-rich findings report. Do not advertise bounded or full SARIF reporting without additional work.                                                        |
| Runtime          | `composer.json`                                                                                                      | DisenchantIt currently requires PHP `^8.5`; some prose says 8.4. Effective CLI constraints must be solved from all actual manifests, not documentation.                                                                           |
| CommandIt        | `../CommandIt/src/SDK/CommandIt.php`, `../CommandIt/src/Adapter/CLI/ConsoleCommandBridge.php`                        | Definitions, handlers and a Symfony bridge exist; Symfony is suggested rather than required. Bridge output and success/failure exits are currently constrained; array options and aliases are not projected.                      |
| Raw argv         | `../CommandIt/src/Adapter/CLI/ArgvInputParser.php`                                                                   | It is a parser, not an application; it can consume a positional after a boolean option as its value. Do not rely on it for the application without an upstream fix and tests.                                                     |
| Configuration    | `../ConfigureIt/src/Core/ConfigurationBuilder.php`                                                                   | When layers are registered, flat sources are ignored. Explicitly compose and test every layer.                                                                                                                                    |
| ConfigureItRunit | `../ConfigureItRunit/src/ConfigureItExecutions.php`, its integration test                                            | It instruments configuration resolution, not the entire command. Pass the callback reporter to `builder->build($reporter)->resolve()`; the helper's example suggesting `resolve($reporter)` is inconsistent with the current API. |
| Config trust     | `../ConfigureIt/src/Adapter/PhpLoader.php`                                                                           | PHP configuration is executed. Analysed code and trusted executable configuration are distinct boundaries; default to non-executable data.                                                                                        |
| RunIt            | `../RunIt/README.md`                                                                                                 | Default classification, provenance and publication policies can drop artifacts. Delivery and stage-level telemetry cannot be assumed.                                                                                             |

The DisenchantIt source-text invariant and existing contracts remain authoritative.
Correct conflicting guide/manifest statements as a separately reviewed prerequisite.

## 3. Architecture And Package Boundaries

Confirmed package: `it-pack/disenchant-it-command`, directory
`src/DisenchantItCommand`, executable `disenchant`, namespace
`ItPack\DisenchantItCommand`. See [CLI_PHASE_0.md](CLI_PHASE_0.md) for the initial dependency solve and
its limitations. Choose final Composer constraints for the implemented package. Require
Symfony Console explicitly in whichever installable package actually supplies the
Symfony application; CommandIt's suggestion does not install it. Start with one
package if optional dependencies can be expressed honestly. If consumers need a
Symfony-free installation, split a command package and console package rather than
pretending a mandatory dependency is optional. Decide this before publishing APIs.

```text
Programmatic caller --> CommandIt definitions / bus --> use-case handlers
Symfony application --> CommandIt console projection --> same bus / handlers
                                                   |--> configuration resolution
                                                   |--> source discovery + IO ports
                                                   |--> DisenchantIt SDK
                                                   |--> result/report ports
                                                   +--> optional execution adapters
```

- Define independently registrable commands with typed input and result contracts;
  a caller may invoke one without creating a Symfony application or using globals.
- Keep CLI parsing, rendering and exit mapping outside domain handlers. Compose
  factories and ports at the application boundary; provide testable filesystem,
  clock, cancellation and output seams where there is a concrete need.
- Use CommandIt's registry and bus. Put generic command, result and Symfony
  projection capabilities in CommandIt; keep CLI-specific behavior in this package.
  Use a thin package-owned adapter where appropriate without duplicating logic.
- Integrate ConfigureIt at the boundary, and ConfigureItRunit for actual configuration
  resolution when RunIt is enabled. Model the whole command execution separately.
- DeriveIt and DeriveItRunit are not dependencies of this CLI; its commands do
  not require derivation.
- External telemetry and format adapters do not leak into DisenchantIt contracts.
  Optional integration packages or composition modules must have explicit dependency
  and failure boundaries.

## 4. Product Contract

Confirmed application name `disenchant` and command names; individual switches remain
subject to compatibility testing and the final configuration contract:

| Command             | Purpose                                                                         | Writes source?             |
|---------------------|---------------------------------------------------------------------------------|----------------------------|
| `detect [paths...]` | Report candidates and classifications, without promoting them                   | Never                      |
| `check [paths...]`  | Compute the same final output as `fix`, report whether changes are needed       | Never                      |
| `fix [paths...]`    | Compute, validate and safely apply proposed source and optional SemConv changes | Yes, only after validation |
| `config:validate`   | Resolve and validate effective configuration without scanning source            | Never                      |
| `config:explain`    | Show redacted effective values and their provenance                             | Never                      |
| `init [dir]`        | Create an initial `disenchant.json` in the selected directory                  | Never (writes config)      |

`init` is implemented. Its optional directory argument selects
where to create `disenchant.json`; when omitted, it uses the invocation working
directory. A relative directory is resolved from that working directory. Generate
valid configuration containing explicit defaults for the current schema, usable by
the existing configuration loader, without scanning or modifying source. Generated
`paths: ["src"]` is relative to the configuration directory; the omitted-path
default is relative to the invocation directory. The approved destination policy
requires an existing non-symlink directory, exclusive creation without overwriting
an existing destination, and errors for directory or write failures. The command
rejects parent components and destinations outside the invocation directory; the writer
also rejects symlink path components. These checks
do not make concurrent filesystem changes race-proof.

`fix --dry-run` must be equivalent to `check` for proposed content and zero writes;
it must not merely invoke the SDK's recorded-plan mode and claim to show the final
diff. `detect` findings do not themselves imply rewriteable changes. A check with
SemConv enabled computes source and registry output in memory or bounded staging,
without mutating existing files, and compares both. A fix on a clean tree is a no-op;
the second fix and following check must also be clean.

Illustrative interface, not a claim about the present Symfony bridge:

```sh
vendor/bin/disenchant detect src --format=json
vendor/bin/disenchant check src --config=disenchant.json --format=json
vendor/bin/disenchant fix src --min-occurrences=2 --verify-syntax
vendor/bin/disenchant fix src --dry-run
vendor/bin/disenchant config:explain --config=disenchant.json
vendor/bin/disenchant init
vendor/bin/disenchant init path/to/project
```

Support path arguments, config location, minimum occurrences, explicit feature and
scope controls, output format, verbosity, and verification as the corresponding
capability becomes available. Repeatable paths/options and mutually exclusive flags
need deliberate projection and parser tests; do not assume the current bridge handles
them. Support non-interactive invocation by default, honor standard output streams,
and avoid prompts in CI. `--help` and `--version` must work without scanning or
requiring project config. Design command naming and a potential `--` terminator test
for paths beginning with `-`.

### Exit codes

Proposed stable process contract: `0` successful and clean (or successful `fix`,
including changes); `1` check/dry-run has proposed changes; `2` invalid usage or
configuration; `3` processing, verification or IO failure, including incomplete
application; `130` interruption where supported. Errors take precedence over changes.
Detection returns `0` on successful analysis regardless of findings; it is not a CI
gate unless an explicit future policy says otherwise. Publish exact precedence and
map all typed results consistently; do not rely on the stock bridge's binary exit
mapping. Machine output goes to stdout, diagnostics to stderr, without ANSI/progress
contamination. Default to text, including on configuration errors; explicit JSON
remains available. CLI diagnostics use safe human-readable messages rather than
internal diagnostic codes, which remain available to programmatic consumers.
Broken pipes and write failures must not report success.

## 5. Feature Coverage And Gaps

The plan's acceptance matrix must be checked against the actual SDK and tests at
implementation time. Expose only supported controls, and distinguish defaults from
opt-in features.

| Capability          | Required CLI treatment                                                                                                                                                                           |
|---------------------|--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| Detection           | Strings, contextual numerics and raw tokens; existing exclusions, roles, naming contexts, paths and thresholds. Preserve SDK semantics rather than reclassify.                                   |
| Promotions          | Constant, currently supported backed-enum/flag-set strategies and opt-in FQCN conversion; report what was actually selected. Test independently and in combinations.                             |
| Naming              | Wire supported naming policy and dictionary; validate collisions and invalid identifiers via the SDK; do not invent fallback names silently.                                                     |
| Scope               | Deterministic relative paths, includes/excludes, excluded values, test-directory and heredoc controls where exposed. Namespace filters remain unavailable until implemented and tested upstream. |
| SemConv             | Existing registry merge, collisions, aliasing and preservation of prior entries; deterministic cross-file accumulation. Do not imply enum or flag-set artifacts become SemConv entries.          |
| Diagnostics         | Candidate location where truly available, classification, selected action, skipped reason and processing errors; never fabricate precise locations.                                              |
| Verification        | Verify proposed content before writes; the parser-only check is not independent of detection and does not guarantee compiler acceptance or semantic correctness.                                   |
| Execution recording | Support a no-op default and optional recorder, subject to boundedness and redaction; artifacts are not the primary report.                                                                       |

Some controls are not configurable through `DisenchanterFactory::create()` today.
Prefer a reviewed upstream factory/configuration extension with tests and a backward
compatibility decision over duplicating internal assembly. If lower-level composition
is chosen, document its compatibility boundary and verify parity with the default
factory. Unsupported options must fail validation, never silently do nothing.

## 6. Configuration Contract

Decode configuration with PHP's JSON decoder and validate the resulting object against
JSON Schema using `justinrainbow/json-schema`. JSON objects remain distinct from arrays
for validation. Duplicate object keys follow PHP's last-key-wins behavior, including
equivalent escaped keys; schema validation cannot detect keys already discarded by the
decoder. Keep bounded input and depth limits, reject invalid structures and unsupported
fields, and avoid maintaining a second custom JSON parser. This replaces the earlier
Phase 0 duplicate-key rejection decision.

The draft-04 file schema remains authoritative for JSON input and is checked before
merging, including for values later overridden. The standard application factory
injects ConfigureIt's native Nette schema to validate the merged graph; resolver path
validation remains separate. Programmatic `ConfigurationResolver` construction without
its optional schema skips merged-graph schema validation. The default
layer and `init` use shared values, with their different path bases preserved. The
loader checks the file's type and identity across open and performs a bounded read;
these guards are not race-proof containment.

In the current checkout ConfigureIt's builder registers explicit default, file,
environment and CLI layers. Non-file layers use in-memory data;
`SelectedConfigurationFile` is the file layer's guarded source, reader and loader,
performing read, decoding and file validation during resolution. A pipeline wrapper
captures the merged graph for per-field source provenance.

`SafeConfigurationSchema` deliberately does not expose typed declarations, so merged
graph validation does not depend on ConfigureIt's separate unreleased nullable
typed-snapshot change. This design targets released ConfigureIt 1.2.0 compatibility,
subject to an isolated released-dependency test. The command manifest allows `^1.2.0`
with `nette/schema: ^1.3`, and the local path repository's 1.2.0 label does not prove
compatibility. Verify the actual release graph and any necessary dependency floor; this
is not a promise to release.

ConfigureIt SchemaDocs generates draft 2020-12 and does not establish representation
of custom assertion callbacks, so its output is not a replacement for the published
draft-04 schema. ConfigureIt Testing provides graph fakes and Nette assertions, not
coverage of guarded file reads, filesystem policy or CLI integration. Schema parity
and the broader plan and its gates remain in progress.

The command package has already been published on Packagist, including version
`0.4.0`; that release does not establish that the current checkout or full plan has
been released or completed.

The provisional schema is shipped as
`src/DisenchantItCommand/schema/configuration.schema.json`. It requires `version: 1`
and defines `paths`, `exclude`, `minOccurrences`, `promotion`, `output`, `verification`
and `semconv`, rejecting unknown properties. Path lists are capped at 1,000 entries;
individual path strings at 4,096 characters when `mbstring` is available, otherwise
4,096 bytes; `minOccurrences` is 1–999,999. The resolver additionally enforces a
4,096-byte limit on supplied and normalized paths, regardless of schema acceptance.
The JSON input limit remains 256 KiB and nesting is limited to 32 containers. File
loading enforces these limits, but schema acceptance does not imply that every
setting is supported by detection. The schema and resolver limits differ; consumers
must not treat schema validation alone as full path validation.

Use ConfigureIt for resolution and validation, with one explicit layer strategy:
defaults < selected config file < documented environment variables < explicitly
supplied CLI arguments/options. Track absence separately from `false`, zero, empty
string and empty list; Symfony defaults must not accidentally override file values.
Specify list replacement versus append per field (default: replace); reject unknown
keys, duplicate conflicting options and invalid combinations. Test each precedence
pair and end-to-end mixed-source cases, including explicit negation of booleans.

Proposed JSON configuration, subject to the final schema and adapter capabilities:

```json
{
  "version": 1,
  "paths": ["src"],
  "exclude": ["vendor/**", "var/**"],
  "minOccurrences": 2,
  "output": {"format": "text"},
  "verification": {"syntax": true},
  "semconv": {"enabled": false}
}
```

- Define the schema, types, defaults, merge behavior, schema-version migrations,
  bounds and path bases in code and documentation. Validate before source reads or
  writes. CLI positional paths override configured paths only when supplied.
- Default to a non-executable format such as JSON with a size limit. Config discovery
  must have a deterministic search boundary and ambiguity/error policy. Relative
  config paths resolve against the configuration file's directory; CLI paths resolve
  against the invocation directory, unless explicitly specified otherwise.
- Environment variables use a documented allowlist and parsing rules; do not dump
  the environment. Config explanation redacts sensitive values and reports origin,
  not secrets. Errors must not echo untrusted source/config payloads by default.
- Executable PHP config is disabled by default; if added, require an explicit trusted
  opt-in, disclose code execution, and never confuse it with analysed files. Disable
  includes by default; if enabled later, constrain roots, cycles, size, nesting,
  symlinks and remote access. Do not load project bootstrap or Composer autoloaders
  from the analysed tree.
- To instrument resolution, build the resolver inside the
  `ConfigureItExecutions::run` callback using the supplied reporter. Establish which
  execution is parent/child using supported RunIt context APIs; do not assume this
  helper alone covers the CLI lifecycle.

## 7. File And Rewrite Safety

1. Resolve allowed roots and explicit paths; normalize paths and define case and
   separator behavior. Pass a stable root-relative path to the SDK. Sort discovered
   files deterministically. Define overlapping roots, duplicate paths, unreadable
   files, unsupported extensions and empty matches; do not silently skip errors.
2. Default to regular `.php` files and no symlink following. Do not exclude directories
   based on their names; honor caller-configured exclusions and exclude the configured
   registry. Reconcile the SDK's separate default scope before reporting any discovered
   file as analyzed. Enforce root boundaries
   after canonicalization, including registry destinations. Define explicit-file
   versus excluded-path behavior and test both. Avoid scanning the registry as input.
3. Read each file as bytes with configured per-file and total limits; fingerprint the
   original and preserve encoding/newlines and permissions where supported. Detect
   invalid inputs rather than corrupt them. Plan files in stable order and thread the
   evolving SemConv source through each SDK call in memory or bounded staging.
4. Compute all proposed outputs, including a new or updated registry. Detect name
   collisions, conflicting destinations and inconsistent changes before writing.
   Compare original/proposed bytes, make a deterministic plan and validate results.
   If a plan exceeds resource limits, fail explicitly, not partially.
5. Verify proposed output before writes. The standard application factory injects a
   verifier for check and fix, including dry runs, even when `verification.syntax`
   is false. Direct use cases without a verifier can skip verification when false,
   but must fail if it is true. A verification or planning failure prevents writes.
6. Before each replacement, revalidate file identity, type and content fingerprint;
   reject detected concurrent modification or path/symlink substitution. These checks
   reduce accidental overwrites but do not guarantee race-proof containment. Stage
   temporary files in the destination directory with restrictive permissions, flush as supported, preserve
   relevant metadata and use same-filesystem atomic rename where supported. Define
   platform-specific behavior and refuse unsafe fallbacks by default.
7. Multi-file replacement is not atomic. Define write ordering and report detected
   failures and known partial application, including affected paths. Do not perform
   automatic rollback. Before fixing, users who need to restore the exact pre-fix
   state should create a checkpoint of every affected file, including uncommitted,
   untracked and ignored files: commit or stash tracked and untracked changes as
   appropriate, and separately back up ignored files (or use a full file backup).
   Inspect the working tree and checkpoint before restoring, to avoid overwriting
   pre-existing work. A clean tracked tree is not required; journaling and automatic
   recovery are not release requirements.

Check, detect and dry-run must not create source, registry, lock, backup or staging
files in the target tree. The verifier parses the proposed bytes in-process with
`nikic/php-parser`, without staging, a lint fallback, or executing or autoloading
analyzed source.

Parser acceptance is not PHP compiler acceptance, semantic validation, or a project
test. Because detection uses the same parser family, verification is no longer an
independent parser check. Removing the subprocess also removes its timeout and process
isolation; in-process parsing may consume substantial time or memory, and fatal
resource exhaustion can terminate the command. Input limits do not guarantee peak
memory or runtime bounds; use appropriate external limits and isolation. The change
removed `phpBinary`, `timeoutSeconds`, and `maxOutputBytes` from the concrete
`PhpSyntaxVerifier` constructor, breaking direct callers that pass them, while keeping
`SyntaxVerifierInterface`, verification status and diagnostics unchanged.

No changes to analyzed source can be considered verified until preview/fix parity,
verification and idempotency tests pass. A diff view is a future option, not an
initial-release requirement.

After `fix`, run `php -l` over the applied files before committing. Parser acceptance
is not PHP compiler acceptance, so the in-process verifier is not a substitute for a
final lint pass over applied output.

## 8. Reporting, Security And Operations

- Define a versioned, vendor-neutral result: command status, counts, findings, planned
  changes, bounded diagnostics, verification and partial-write status.
  Assign stable diagnostic codes; avoid source snippets, literal values and absolute
  paths by default. Provide explicit opt-in for sensitive detail, with warnings.
- Provide concise human-readable text and structured JSON. Document absent locations
  rather than synthesizing them. SARIF and diff views are future options, not initial
  release requirements.
- Make practical report and recorder limits configurable; choose initial defaults
  during implementation and adjust them with use. Stream or bound retained data.
  On limits, fail or explicitly mark truncation; never report a complete clean scan.
  Default metric dimensions must not include paths, literal values or identifiers.
- Wrap a command in a RunIt execution if configured, with bounded activities for
  resolve, discover, plan, verify, apply and report as actually supported. Restore
  context in `finally`, preserve the original failure, and make cancellation and
  timeouts explicit. Use ConfigureItRunit's bridge for configuration, recognizing
  its current synthetic stage events and retention limitations; do not promise true
  measured scopes without verification or upstream changes.
- Default to no global providers or network export. Publication is optional and best
  effort: failures must not change successful business results or mask original errors.
  Route publication failures through RunIt's configurable health reporting and its
  fallback path; guard against reporter failure and re-entry. Health reporting can
  be disabled when configured. Storage and retention belong to the destination or CI
  environment. Never use telemetry delivery as proof a scan completed.
- Document Linux as the actively supported OS and the actual resolved PHP version.
  Treat other environments as unverified until their filesystem semantics are tested.

### Shared QA Baseline

The monorepo's `tools/qa/` contains configuration templates and PHPArkitect helpers,
not executables or automatically inherited configuration. During package scaffolding,
copy or include and adapt them to the actual package layout and resolved tool versions:

| Shared resource                                          | Intended package use and checks                                                                                                                                                                                                                       |
|----------------------------------------------------------|-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `tools/qa/codeception.dist.yml`                          | Seed `codeception.yml`; configure and build actual unit, integration and subprocess suites, support directories, autoloading and coverage scope. The template alone does not define complete suites.                                                  |
| `tools/qa/phpstan.neon.dist`                             | Use the `max` analysis baseline; verify effective paths for source and first-party tests, generated-code exclusions, cache and PHP target against the resolved runtime requirements. Do not hide first-party errors with a baseline or broad ignores. |
| `tools/qa/.php-cs-fixer.dist.php`                        | Copy or adapt the style baseline and finder to the package, including the executable where appropriate. Direct inclusion leaves `__DIR__` pointing at `tools/qa`, so verify the effective finder.                                                     |
| `tools/qa/infection.json5`                               | Seed mutation testing with the Codeception adapter, actual suite name and writable logs. Its zero MSI floors are a baseline only; measure and set meaningful package-appropriate MSI and covered-MSI thresholds, accounting for CLI overrides.        |
| `tools/qa/phparkitect/base.php` and `forbid-sibling.php` | Build rules for the actual namespaces, layers and composition boundaries; test rule coverage and representative violations, including root classes. Forbid inappropriate core imports without excluding the optional RunIt integration boundary.      |
| `tools/qa/CONVERSION_NOTES.md`                           | Consult migration recipes, but verify historical status claims against current package manifests, workflows and tool versions.                                                                                                                        |

Use the repository's `just-bases/*` development baseline and add direct tooling
dependencies where actually needed; do not introduce direct PHPUnit as the test
framework. Expose `test`, `test:unit`, `cs:check`, `cs:fix`, `analyse`,
`architecture`, `mutation`, `security:audit` and `quality` scripts. The new package's
`quality` gate runs style, analysis, architecture, tests, mutation and audit in that
order. Record effective scripts and thresholds rather than assuming another package's
gate includes them: DisenchantIt's current `quality` does not run mutation.

Shared helpers referenced outside the package must be available to development QA in
a split checkout; validate this separately from a clean runtime consumer install.
Ensure repository QA discovery, the explicit CI package matrix and release/split
registration include the new package as appropriate. Verify CI actually runs the
intended gate rather than assuming matrix inclusion implies it.

Coverage reports must identify the driver, source scope and denominator; use line
coverage as the denominator, apply agreed thresholds to a combination of coverage
metrics, and report integration coverage separately. Distinguish collecting reports
from enforcing thresholds. Record production-only and full dependency-audit scope and
results, including any unavailable checks, without implying one covers the other.

## 9. Phased Implementation

Each phase has a reviewable deliverable and a gate; a later phase does not convert a
failed earlier gate into a passing release.

The maintainer approved the documented Phase 0 defaults and cross-package directions;
see the [approval checkpoints](CLI_PHASE_0.md#maintainer-approval-checkpoints) for
scope. Specify and verify outstanding contract details separately; implementation and
release verification remain separate gates.

### Phase 0: Contracts And Decisions

1. Inventory public SDK, adapter behavior, supported PHP/Composer constraints, tests,
   documentation drift and sibling integration versions. Produce a traceable feature
   matrix including defaults and unsupported controls.
2. Decide package name/split, command names, outputs, exit codes, schema/versioning,
   configuration trust and filesystem support. DeriveIt is not needed.
3. Prototype CommandIt's Symfony bridge against exit codes, typed results, array
   inputs, streams and safe errors. Record whether an upstream change or a thin
   custom projection is required. Similarly test ConfigureIt layer precedence.
4. Document consequential package, integration and execution decisions. Identify
   required upstream changes; the maintainer approves them.

Gate: the planning evidence and approved decisions are reviewed, and each feature maps
to inspected behavior, an explicitly unsupported capability or a locally tracked task
with an owning boundary and acceptance criteria. CLI implementation, security and
release tests remain in their respective later phases; no passing test is implied.

### Phase 1: Package Skeleton And Standalone Commands

1. Scaffold Composer metadata, PSR-4 namespace, minimal executable wiring, package
   documentation and monorepo path/release configuration as appropriate. Declare
   direct dependencies honestly and validate a clean consumer install.
2. Define typed requests/results, stable diagnostic codes and a composition root;
   register commands with CommandIt and exercise individual handlers via its bus.
3. Add the Symfony application via the approved projection, help/version and correct
   process exit mapping; test in subprocesses. Do not duplicate handler logic.
4. Adopt and validate the shared QA templates and package scripts described above;
   wire package discovery and CI deliberately, including split-checkout QA needs.

Gate: programmatic and CLI entry points execute the same fake use case, with proven
argument, stream and exit equivalence; no filesystem mutation occurs.

### Phase 2: Configuration And Discovery

1. Implement typed schema, layers and provenance, config validation/explanation and
   safe JSON loading. Wire precedence with explicit presence tracking.
2. Implement deterministic, bounded source discovery and safe path handling with
   injected IO; distinguish missing files, exclusions and empty scans.
3. Exercise malformed/untrusted configuration, path traversal, symlinks, unreadable
   files, duplicate paths, invocation from different directories and resource limits.
4. Integrate enough of Phase 3's read-only detection path to verify the actual
    configuration-to-discovery-to-SDK flow, including explicitly selected test and
    fixture paths. This integration may proceed before the Phase 2 gate is closed.

The `init [dir]` configuration-generation command is tracked separately from the
read-only gate below. Its config-only write and destination policy are documented
in the command package README; generated configuration is tested through the
existing loader and schema.

Gate: exact resolved inputs and paths are reproducible; invalid config/discovery fails
before any writes. Explain output does not reveal secrets. Verify these properties at
the available component boundaries and through the read-only executable; check and
fix behavior is verified separately in Phase 4.

### Phase 3: Detection And Reports

Read-only integration may overlap Phase 2 to supply its executable gate evidence.
The Phase 3 gate still requires the Phase 2 gate and all detection/reporting criteria;
starting this work early does not imply either gate has passed.

1. Connect SDK detection and the minimum necessary factory/configuration extensions;
   honor the feature matrix without changing DisenchantIt semantics.
2. Build text and structured JSON reports with configurable limits. Separate
   findings from execution artifacts; SARIF may follow later.
3. Add source fixtures for strings, numeric contexts, enums, exclusions, naming,
   multiple classes and parsing failures; test deterministic ordering and privacy.

Gate: standalone and console detection agree, are read-only and report errors without
marking incomplete analysis clean.

### Phase 4: Check And Fix

1. Implement one shared plan function that computes proposed source bytes without
   writes, including SDK promotion targets and opt-in FQCN behavior. Define a reliable
   change predicate based on final content, not merely candidates or recorder events.
2. Implement check, fix dry-run and fix from the same plan; verify proposed changes
   as described in section 7 and use guarded per-file replacement. Respect exit precedence.
3. Test golden preview/fix byte parity, no-change behavior, idempotency, original
   exceptions, failed verification, races and interrupted/failed writes.

Gate: check and dry-run never mutate target files, match a subsequent fix on unchanged
input, and failures are explicit. Document the limitations of multi-file commits.

### Phase 5: SemConv And Complete Feature Parity

1. Add deterministic in-memory/staged cross-file registry accumulation and aliasing,
   preserving existing entries. Ensure check previews both registry and source.
2. Cover new/existing registry, identical/different-value collisions, alias
   idempotency, scope exclusions, alternate paths and registry/source write conflicts.
3. Complete supported scope, naming, dictionary and promotion configuration. Extend
   SDK composition for missing controls; namespace filtering remains a feature choice.
4. Test write failures and document partial application and manual recovery. Multi-file
   fixes are in scope for the initial release without a journal.

Gate: coverage matrix is complete for supported SDK features; SemConv check/fix parity
and second-run idempotency pass on representative projects.

Status: the gate remains open. ~~Naming and dictionary options with SemConv are limited
to an unchanged registry because source inventory does not include every possible PHP
consumer.~~  -> Other php consumers (file extensions other than .php etc.) are a post stable/GA 
release additional feature and NOT part of this plan.   
The new project-inventory change comparison also requires a subsequent SDK

release and clean-consumer verification. See `CLI_TODOS.md` for current evidence.

### Phase 6: Execution, Hardening And Release

1. Wire optional RunIt execution and ConfigureItRunit configuration reporting.
   Verify isolation, supported parent/child relationships, configurable limits,
   best-effort publication, health/fallback reporting (including reporter failure and
   re-entry), and preservation of business results and original errors.
2. Run contract, integration, subprocess, security, concurrency and failure-injection
   suites; validate machine schemas and exercise CI on clean and dirty projects.
3. Add reproducible large-tree benchmarks and memory limits; report measured results,
   not speculative performance claims. Check package installation from a clean
   consumer without monorepo path repositories.
4. Document migration, examples, limitations, support policy, security disclosure,
   exit codes and recovery. Publish compatibility and release notes with resolved
   versions; run the package's actual Composer quality scripts and audits. Record
   mutation and coverage thresholds, coverage scope and individual check results.

Gate: all release criteria below pass, unsupported cases are explicit, and maintainers
approve the package and any cross-package contract changes.

## 10. Verification Matrix And Release Criteria

| Layer           | Required evidence                                                                                                                                                                             |
|-----------------|-----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| Unit/contract   | Schema precedence and absence, command inputs/results, path policies, change predicate, formatting, exit mapping, redaction and limits.                                                       |
| SDK integration | All supported promotion targets and options, source safety, scope path behavior, existing constants, enum backing exclusion, raw numeric tokens, naming, SemConv merge and collisions.        |
| CLI subprocess  | Real executable, help/version, argv edge cases, stdout/stderr separation, every exit category, JSON schema, no colors in machine output and CI non-interactivity.                       |
| Filesystem      | Symlink and traversal attacks, permissions, same-directory staging, concurrent edit and substitution, failed rename/cleanup, interruption, partial application and metadata preservation. |
| Preview         | Detect/check/dry-run never modify target tree; check and fix plans match; unchanged outputs stay byte-identical; second fix/check clean.                                                      |
| Security        | Config injection, executable config opt-in, include policy, path escape, secret-bearing literals/config, report/telemetry redaction, bounded output and external isolation risks.            |
| Resilience      | Parse and verification failures, malformed registry, publication failures, cancellation, resource exhaustion and report write errors preserve correct status where recoverable.              |
| Compatibility   | Supported Linux/PHP matrix from manifests, clean Composer install, independently usable commands, Symfony dependency resolution and supported sibling versions.                               |
| Quality         | Codeception suites, PHPStan, PHPArkitect, coding style, mutation testing and security audit via actual package scripts; document missing tools or failures.                                   |

Acceptance requires no source execution/autoloading, no silent skips or truncation,
documented API compatibility decisions, check/fix parity, a documented partial-failure contract,
deterministic safe reports, and a tested installation and CI example. Full project
test suites are consumer-owned and separate from syntax verification.

## 11. Decisions And Remaining Choices

1. **Package:** A Symfony-free installation is not required. The command package
   may depend directly on `symfony/console`.
2. **DeriveIt:** Neither DeriveIt nor DeriveItRunit is needed for this CLI.
3. **SDK composition:** The CLI is a downstream consumer and may drive additions
   to DisenchantIt. Expose supported scope controls through the SDK composition API;
   the maintainer approves required package changes. Namespace filtering is not
   implemented and remains a separate feature decision. Do not expose it as working
   until implemented and tested.
4. **Multi-file SemConv fixes:** Include them in the initial release. Prepare and
   validate proposed changes before writing; report detected failures and known
   partial application. Per-file replacement is sufficient. Batch atomicity,
   journaling and automated rollback/recovery are out of scope. For exact manual
   recovery, users should checkpoint affected files before a fix, including tracked,
   untracked and ignored files, as described in section 7.
5. **Reports:** Default reports contain available finding metadata, not literal
   values or source snippets; allow explicit source-detail opt-in where supported.
   Make practical limits configurable, with initial defaults informed by use. Provide
   human-readable output and structured JSON. Diff views and SARIF may come later.
   The configured destination or CI environment owns storage and retention.
6. **CommandIt:** Put generic command, result and Symfony projection improvements in
   CommandIt. Keep DisenchantIt-specific CLI behavior in this package and domain
   behavior in DisenchantIt. Use a thin package-owned adapter where appropriate.
7. **RunIt:** Integrate from the outset with optional observation. Test supported
   command/configuration parent-child relationships against the resolved versions.
   Artifact publication is best effort; durable delivery is not required, and
   publication failure must not change the business result or mask its error. Use
   configurable health reporting and its fallback path, and test reporter failures.

Command names, namespace, initial process exit mapping and documented initial security
defaults are approved. Detailed precedence, complete schema and diagnostic details,
and any namespace-filtering implementation remain to be specified and verified. See
[CLI_PHASE_0.md](CLI_PHASE_0.md) for the approved scope and tracked cross-package work.
Keep DisenchantIt core independent of RunIt and console frameworks, and preserve its
source-text safety invariant.
