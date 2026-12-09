# DisenchantIt Command

This package contains the in-progress command and console for DisenchantIt. It is
not ready for production use. `detect` scans source read-only; `check` reports
the changes `fix` would make without writing, and `fix` applies them with a
guarded, per-file atomic replacement. `config:validate` resolves configuration
without scanning source, and `config:explain` reports redacted effective values
and their origins. `init` creates an initial configuration without scanning or
modifying source.

Programmatic console composition can supply an optional SDK execution recorder:

```php
<?php

declare(strict_types=1);

use ItPack\DisenchantItCommand\SDK\ApplicationFactory;

$application = new ApplicationFactory(
    recorder: $recorder,
    recorderHealth: static function (string $code): void { error_log($code); },
    recorderLimit: 10000,
)->build();
```

The recorder defaults to no-op. The limit is a per-built-detector maximum of delivery
attempts, from 1 to 100000, default 10000. The application builds a detector per
command request; repeated SDK `detect()` calls on that detector share its budget. The
per-request limit can be overridden by `output.maxRecorderEvents` (1–100000) in the
configuration file; the constructor `recorderLimit` is the fallback default. Only
detection occurrences with a non-negative integer count are forwarded, rebuilt with that
count alone. Unknown artifacts and extra fields are not forwarded. Recorder overflow is
distinct from a scan failure and from a publication failure: artifact truncation
(`recording_truncated`, the delivery budget overflowed), publication failure
(`recording_delivery_failed`, the delegate recorder threw), and reentrant delivery
(`recording_reentrant`) are reported at most once per built detector through the separate
health callback. None of them changes the scan result, the report, or the exit code; a
source scan that fails is reported separately through the command result. Recursive
delivery through the same composition is suppressed and reports
`recording_reentrant` at most once per active delivery. A missing or throwing callback
falls back to PHP's error log using only the
fixed code; reporting and re-entry failures do not change scan results. A limit bounds
calls to the supplied recorder, not its own storage or external effects. This applies
only to detection composition, not the general-purpose SDK rewrite factory.
Overlapping deliveries through the same composition, including across Fibers, are
also suppressed while a delivery is active; use separate compositions for isolation.

```sh
vendor/bin/disenchant init
vendor/bin/disenchant init path/to/project
```

`init [dir]` creates `disenchant.json` in the supplied directory, or the current
working directory if omitted. Relative directories are resolved from the current
working directory. The destination must be the invocation directory or a descendant;
parent traversal and absolute destinations outside it are rejected. The directory must
exist and its path components must not be symlinks; creation
is exclusive and does not overwrite an existing destination. Directory and write
errors are reported. The initial file contains `version: 1` and explicit defaults
for paths, exclusions, occurrence threshold, promotion, output, verification, and
SemConv. Its `src` path is relative to the generated configuration directory;
when no paths are configured at all, the resolver instead defaults to `src` under
the invocation directory. Explicit values have file provenance and can replace
lower-priority values. The resolver's default layer and the generated file draw their
values from shared defaults, with the path bases described above.
An unsuccessful write or close can leave a partial newly created file. Filesystem
checks are not a race-proof sandbox; use a stable, isolated checkout.

The `config:validate` and `config:explain` commands accept `--config=FILE` and `--format=text|json`, with
results on stdout and human-readable diagnostics on stderr. Without `--config`, only `disenchant.json` in the
invocation directory is considered; no parent-directory search is performed. Files
must be JSON, contain integer `version: 1`, and pass
[`schema/configuration.schema.json`](schema/configuration.schema.json). The maximum
file size is 256 KiB. This draft-04 schema remains authoritative for file input, before
merging. The standard application factory injects ConfigureIt's native Nette schema
to additionally validate the merged graph; it does not replace file validation or the
resolver's path checks. Unknown fields and unsupported versions are rejected; there is
no automatic migration. Duplicate JSON object keys use PHP's last-key-wins behavior.
PHP configuration, includes, and project bootstraps are not executed. On Linux,
configuration files are checked as regular files, opened nonblocking and checked again
for type, device and inode before a bounded read. This avoids waiting on a FIFO
substituted between checks and open on Linux; filesystem races are not eliminated.

The ConfigureIt builder registers explicit default, file, environment and CLI layers.
The file layer uses guarded discovery and bounded reading with JSON schema validation.
A pipeline wrapper captures the merged graph to retain per-field source provenance.

Programmatic construction of `ConfigurationResolver` without its optional schema
skips merged-graph schema validation; the standard application factory supplies it.
`SafeConfigurationSchema` deliberately does not expose typed declarations, so graph
validation does not depend on ConfigureIt's separate nullable typed-snapshot change,
including for the default `semconv.path: null`. The environment integration requires
the ConfigureIt changes targeted for version 1.2.0, declared as `^1.2.0` with
`nette/schema: ^1.3`. The local path repository labels the checkout 1.2.0; this is not
evidence of a published release. Release and isolated released-dependency verification
are prerequisites for publishing this integration.

ConfigureIt SchemaDocs emits draft 2020-12 rather than this draft-04 contract and
does not establish that custom assertion callbacks are represented. ConfigureIt Testing
provides graph fakes and Nette assertions, not file-loading, path-safety or CLI
integration coverage. Neither replaces the existing schema and boundary tests.

Resolution precedence is defaults, selected file, allowlisted environment, then
explicitly supplied paths and exclusions passed to the resolver. Configuration
inspection commands expose `--config` and `--format`, not path or exclusion options. `detect`
accepts positional paths, repeatable `--exclude`, `--config` and `--format`.
Supplied lists replace lower-priority
lists. File-relative source and registry paths are based on the file's directory;
CLI paths are based on the invocation directory. The default source path is `src`
under the invocation directory. `DISENCHANT_MIN_OCCURRENCES` accepts integers from
1 through 999999; `DISENCHANT_VERIFY_SYNTAX` accepts exactly `true` or `false`.
At application construction each variable is read from the first present value in
`$_ENV`, `$_SERVER`, then the process environment; an empty value is present and is
validated rather than falling back. This includes dotenv libraries that do not call
`putenv()`. The resulting environment is a snapshot for that application.
Explanation redacts paths and arbitrary strings. Configuration commands do not scan
source. The format defaults to text and can be selected by `output.format` in the
configuration file or overridden with `--format`; resolution errors default to text
unless a format was explicitly supplied. `init` also accepts `--format=text|json`.
Programmatic diagnostic codes remain available in command results, but CLI error
messages no longer expose those codes on stderr, including in JSON output mode.

The applicable sources differ by field. A higher-priority source only overrides a
field it actually supplies; omitted values retain the lower-priority value.

| Field                         | Default    | File             | Environment                  | CLI                          |
|-------------------------------|------------|------------------|------------------------------|------------------------------|
| `paths`                       | `src`      | replacement list | none                         | positional replacement list  |
| `exclude`                     | empty list | replacement list | none                         | `--exclude` replacement list |
| `minOccurrences`              | `1`        | integer          | `DISENCHANT_MIN_OCCURRENCES` | none                         |
| `scope.includePaths`           | empty list | glob list        | none                         | none                         |
| `scope.excludePaths`           | empty list | glob list        | none                         | none                         |
| `scope.excludeLiteralValues`  | empty list | string list      | none                         | none                         |
| `scope.ignoreTests`            | `false`    | boolean          | none                         | none                         |
| `scope.maxHeredocBodyChars`    | `4096`     | integer          | none                         | none                         |
| `promotion.fqcn`              | `false`    | boolean          | none                         | none                         |
| `promotion.flagSets`          | `true`     | boolean          | none                         | none                         |
| `promotion.backedEnums`       | `true`     | boolean          | none                         | none                         |
| `output.format`               | `text`     | `text` or `json` | none                         | `--format`                   |
| `output.includeSourceDetails` | `false`    | boolean          | none                         | none                         |
| `output.maxFindings`          | `10000`    | integer          | none                         | none                         |
| `output.maxReportBytes`       | `10485760` | integer          | none                         | none                         |
| `output.maxDiagnostics`       | `1000`     | integer          | none                         | none                         |
| `output.maxRecorderEvents`    | `10000`    | integer          | none                         | none                         |
| `verification.syntax`         | `false`    | boolean          | `DISENCHANT_VERIFY_SYNTAX`   | none                         |
| `semconv.enabled`             | `false`    | boolean          | none                         | none                         |
| `semconv.path`                | `null`     | path or `null`   | none                         | none                         |

`--format` selects console rendering; it is not part of the resolver's CLI layer.
The schema requires file `version: 1`; this is not a separately overridable setting.

Scope path globs are matched by the SDK against root-relative source paths after
discovery. They do not change discovery itself. A heredoc limit of zero is
unlimited; positive limits are capped at 1,000,000 bytes. Scope lists and their
values are redacted in configuration explanations. An empty `scope` object uses
defaults; explicitly empty scope lists retain their file origin. Namespace filters are not
available. These semantics were verified against the local SDK checkout; compatibility
with the released versions permitted by the dependency constraint has not been verified.

### SemConv Configuration

The configuration accepts `semconv.enabled` and `semconv.path`; they default to
`false` and `null`. A non-null path in a configuration file is resolved relative to
that file's directory and must satisfy the path and discovery-root restrictions below.
When enabled, `semconv.path` must identify a registry destination. `check` and
`fix` plan a shared registry and source aliases together; `check` and
`fix --dry-run` do not write them. Detection does not support enabled SemConv.
The destination's parent directory must already exist. Existing registry files must
have the restricted generated shape supported by the SDK, not arbitrary PHP content.
Adding registry constants can change the behavior of pre-existing references outside
the inventoried `.php` sources, including `.inc` and `.phtml` files or external
consumers. Review those references before applying registry changes.

Generated aliases reference `\Generated\SemConv`. The consuming project must arrange
for that interface to be autoloadable at the configured registry path before using the
rewritten code. The CLI does not modify or validate project autoload configuration.
New registry files use the process umask; existing file permissions are preserved by
guarded replacement. Creating a new registry requires hard-link support in its parent
filesystem. Multi-file application is not atomic; see recovery guidance below.
Planned destinations are rechecked before application. An unchanged registry and a
registry written by the same run are rechecked before each source write. If the
written registry cannot be read back or does not match the proposal, application
stops and reports the registry as applied. These checks do not provide race-free
containment.
The command requires SDK `^1.3.8` and CommandIt `^1.1`. Older SDK releases lack
some rewrite and collision safeguards; do not lower the SDK constraint without
independently verifying those behaviors. A local path dependency alone does not
establish compatibility with the published SDK or command package. An isolated
command-package copy passed targeted SemConv and check/fix tests with published SDK
1.3.6; this was not a published command-package installation or full release test.

For `check` and `fix`, including dry runs, the standard application factory injects a
syntax verifier even when `verification.syntax` is `false`, so proposed changes are
verified before any fix writes. A direct use-case composition without a verifier can
skip verification when the setting is false; enabling it without a verifier fails.
The verifier parses proposed bytes in-process using `nikic/php-parser`,
without a PHP lint fallback or executing, including, requiring, or autoloading the
analyzed source. Parser acceptance is not PHP compiler acceptance, semantic validation,
or a substitute for project tests; detection uses the same parser family, so this is
not an independent parser check. There is no subprocess isolation or
timeout: parsing can consume substantial memory or time in the command process, and
fatal resource exhaustion can terminate it. Use external resource limits and isolation
appropriate to the input. The existing per-input limits are not peak-memory or runtime
guarantees.

The concrete `PhpSyntaxVerifier` no longer accepts constructor arguments `phpBinary`, `timeoutSeconds`, and
`maxOutputBytes`, breaking direct callers that supply them. The
`SyntaxVerifierInterface` and existing verification status and diagnostic contracts
remain unchanged.

After `fix`, run `php -l` (or another PHP linter) over the changed files before
committing. Parser acceptance is not compiler acceptance: `nikic/php-parser` accepts
some inputs that the PHP compiler rejects, so verification before writes is not a
substitute for a final lint pass over applied output.

Path and exclusion lists contain at most 1,000 entries. Paths must be valid UTF-8,
and the resolver limits both supplied and normalized paths to 4,096 bytes, even when
the JSON Schema validator counts Unicode characters. Parent traversal, control
characters, backslashes and colons are rejected. Empty lists replace lower-priority
lists; an omitted list leaves the lower-priority value intact. Schema acceptance of
promotion, verification or SemConv settings does not mean all operations support
those settings.

**Naming and dictionary:** `naming.prefix`, `naming.suffix`, and `naming.casing`
(`none`, `upper_snake`, or `lower_snake`) configure generated names. `dictionary`
maps literal values to identifier-shaped names. Dictionary keys are limited to
4,096 bytes and the dictionary to 1,000 entries. `config:explain` reports the
settings and origins while redacting affixes and dictionary contents. `detect` is
read-only and reports findings rather than proposed names.

When naming or a dictionary is configured, `check` and `fix` inventory PHP sources
across the bounded discovery root, including files excluded from rewriting. They
validate both the original snapshot and the combined proposed sources before writes;
excluded files are not changed. The inventory conservatively rejects unresolved
relationships, anonymous or conditional declarations, and other unsupported dynamic
constructs, so some otherwise valid projects cannot use these settings. Sources and
dependencies outside the root and runtime-created aliases cannot be proven safe.
Naming and dictionary settings can be combined with SemConv only when the registry
remains unchanged. Creating or updating it with these options fails closed because
PHP consumers outside the inventoried `.php` sources may reference new constants.
As with other discovery and write guards, concurrent filesystem changes are not a
race-free security boundary.

The project-inventory comparison used by naming- or SemConv-enabled check and fix
is newer than the published SDK `1.3.8` allowed by the manifest. Until an SDK release
containing that comparison is available and the dependency constraint is updated,
the local path dependency is required for these operations; the published combination
must not be released as compatible. Test the released artifacts without path
repositories before release.

**Promotion safety limitation:** `promotion.flagSets` and `promotion.backedEnums`
independently enable SDK targets and default to `true`. The SDK uses enum backing
values for scalar replacements and rejects float or mixed-kind enum groups. Disabling
flag sets alone may still allow the backed-enum target to handle a group; disabling
both may instead reject mixed-value groups. Generated type and inherited constant
collisions are not fully resolved. Review proposed changes and run the project's tests.

The invocation directory and generated default `src` path are subject to the same
path validation and byte limit even when an explicit path list replaces the default.

Discovery components provide sorted root-relative paths, Symfony Finder traversal,
and use the same lexical policy for discovery, reading, and report paths: valid UTF-8,
at most 4,096 bytes, without Unicode category C characters, backslashes, colons,
empty components, or `.` and `..` components. The empty path denotes the discovery
root only; source and report paths cannot be empty. These lexical checks do not replace
the independent filesystem safety checks at discovery and read time.
Discovery also provides
case-sensitive `*`, `?`, and `**` exclusions, and bounded source reads. `?` matches one
Unicode character, not one byte. The discovery factory binds the
filesystem adapter and resolved-discovery component to one canonical root; all
selections, exclusions and registry destinations must lie within it. Source snapshots
support ordinary change detection but do not provide race-proof filesystem containment.
File-origin exclusions are based on the configuration directory, and supplied
exclusions on the invocation directory; bracket expressions are not supported.
On Linux, source files are opened nonblocking so that a FIFO substituted after the type
check can be rejected without waiting for a writer. Use an isolated, stable checkout;
other concurrent filesystem changes are not guaranteed to be detected safely.
Discovery does not exclude directories by name, including `tests`, `fixtures`, `var`,
or `vendor`. Detection uses an explicit SDK scope that does not silently exclude
these directories.

`detect` uses the invocation directory as its discovery root, reports root-relative
paths, line numbers and roles, and omits literal values and source snippets. Findings
are ordered by path, line and role; they are candidates, not guaranteed changes. Text
and versioned JSON output use the same result; findings alone exit 0. Diagnostics go
to stderr. Detection honors
`minOccurrences` and `promotion.fqcn`; it rejects enabled `output.includeSourceDetails`,
`verification.syntax` and `semconv.enabled` rather than silently ignoring them. It
accepts `output.maxFindings` from 1 to 10,000, defaulting to 10,000. Exceeding it
fails the scan as incomplete and discards findings rather than reporting a partial
result as complete. Source files are read but never executed or modified.
`output.maxReportBytes` limits serialized text or JSON console reports to 1 through
67,108,864 bytes (64 MiB), defaulting to 10,485,760 bytes (10 MiB). An oversized
report is suppressed, a diagnostic is written to stderr, and the command exits 3;
reports are not truncated. The limit excludes the trailing output newline and is
checked after serialization, so it is not a peak-memory bound. If configuration
cannot be resolved, the default limit applies.
With the SDK parser-failure contract in this checkout, syntax errors produce a
`DIC_PARSE_FAILED` diagnostic; unrelated detection failures produce a generic internal
diagnostic. Both yield an incomplete result and discard earlier findings. Detection is
fail-fast and emits at most one diagnostic; `output.maxDiagnostics` (1–1000, default
1000) bounds the diagnostics retained on any result. If a producer would exceed the
configured limit, the result is marked incomplete with a single `DIC_REPORT_LIMIT`
diagnostic rather than silently truncated; the built-in detection producer's single
diagnostic always fits. Diagnostics are written before the console report. Output writes
can fail after partial bytes have reached a stream, so consumers must check the process
exit code.

When the programmatic fix use case fails while applying changes, files written before
the failure remain changed; there is no automatic rollback. The result reports partial
application status and lists the paths that were applied, so callers can tell what
changed on disk. Apply failures also include a stage-specific diagnostic without file
paths or source contents.

Check and fix report known generated-name collisions and mixed-value constant groups
as `DIC_NAME_COLLISION` without exposing source paths, identifiers, or literal values.
The diagnostic does not identify the affected file or resolve the conflict; planning
fails before any changes are applied.

### Checkpoint And Recovery

Multi-file fixes are not atomic and have no journal or automatic rollback. Before a
fix, identify all potentially affected source files and any registry destination. If
exact recovery matters, create and verify a separate checkpoint of their complete
pre-fix state, including file contents, existence and relevant permissions. Include
tracked files with staged or unstaged changes, untracked files, and ignored files;
also record destinations that do not yet exist. A full file backup outside the scan
tree is one option. A Git commit or stash can preserve tracked and untracked work as
appropriate, but ordinary stashes do not include ignored files; back those up
separately. Preserve the index separately if its staged state must be recovered.
A clean tracked working tree is not a substitute for checking untracked and ignored
files. Inspect `git status --short --untracked-files=all` and
`git status --short --ignored` as applicable before making the checkpoint.

After a failure or interruption, stop further edits and inspect the working tree,
the checkpoint and any reported applied paths before restoring anything. Reports may
not describe every effect after an interruption; compare the actual files with the
checkpoint. Restore only the intended affected paths from the checkpoint, including
their prior contents and permissions, and carefully remove a newly created file only
after confirming it did not exist before the fix and contains no later work. Restore
staged state separately if needed, then inspect the diff and status again. Avoid a
blanket reset, clean, or stash application that could overwrite unrelated or prior
work. Run the project's checks after recovery or a subsequent fix.

[`schema/detection-report.schema.json`](schema/detection-report.schema.json) describes
the provisional version 1 `detect --format=json` stdout report only. It covers current
successful and failed detection results, not programmatic results, other commands,
stderr diagnostics, suppressed oversized reports, or console/usage errors that do not
produce a report. Failure counts are currently an empty JSON array, while successful
counts are an object. The schema validates structure, not count consistency, ordering,
path safety, privacy, or the absence of source execution. It is not a stability promise;
both the schema and report format may change.

Detection uses the SDK's `createWithScope()` API, available from
`it-pack/disenchant-it` 1.3. The declared dependency requires `^1.3`; older SDK releases
allowed by that constraint may not provide the parser-failure contract added in this
checkout. A compatible released minimum must be established before publication.

Discovery deduplicates overlapping selections and sorts the resulting relative paths.
An explicitly selected excluded path, a missing or unreadable path, or a selection
with no matching source files is an error. Explicit non-`.php` files fail; other
non-`.php` files encountered during traversal are skipped. The defaults allow up to 10,000 files,
1,000,000 bytes per source file, 100 MiB total input (including an existing registry),
and 100,000 visited entries. Discovery and source reading check the root's canonical
path, device and inode to detect ordinary root or ancestor replacement, including an
ancestor replaced by a symlink. These checks do not make it a race-proof sandbox.

The provisional programmatic contracts in `src/Command/` register individual
handlers with CommandIt's registry and accept injected use cases without constructing
Symfony. The console projects registered definitions onto the same command bus.
The provisional `ConfigurationJsonDecoderInterface::decode()` now returns an
associative array rather than `stdClass`; `SelectedConfigurationFile` has been
replaced by separate file source, reader and loader adapters. Direct consumers of
those types must update their integrations.
Requests, results, diagnostic codes and limits are not yet stable public contracts.
The command API is organized under `Command\Request`, `Command\Report`,
`Command\UseCase`, and `Command\Dispatch`; earlier flat `Command` class names
are no longer provided. Console command names and options are unchanged.
`ResultFactory` requires an output format at construction, and its result-building
methods `build()` and `withDiagnosticCodes()` accept an optional per-result format.
A supplied format overrides the constructor format on the normal path, and the
constructor format is the fallback when none is supplied; the diagnostic-overflow
branch of `build()` honors the same per-result format. Direct use-case consumers
must inject a preconfigured `ResultFactoryInterface`; the SDK application factory
handles format selection for its own command invocations. These constructor and
factory-method changes are incompatible with earlier programmatic callers: callers
that need a per-result format should pass it to `build()` or `withDiagnosticCodes()`
instead of constructing a separate factory, while callers that relied on the
constructor format alone continue to work unchanged. The SDK factory accepts an
optional execution recorder; without one the SDK supplies its no-op recorder. Full
optional RunIt integration is not yet implemented.

An omitted `scope.maxHeredocBodyChars` now falls back to the documented default of
`4096` (the SDK's `DisenchantScopeInterface::DEFAULT_MAX_HEREDOC_BODY_CHARS`),
matching the configuration reference and `config:explain` output. Earlier programmatic
builds that omitted the field silently collected heredoc bodies of any size (`0`,
unlimited); rely on the default cap or set the field explicitly. An explicitly
supplied value, including `0` for unlimited, is preserved.

`composer lint:complexity` checks every function, method, closure and arrow function
under `src/Command/`, recursively, with a maximum cyclomatic complexity of 5. Each
function-like body starts at 1; decisions include conditional branches, loops, catches,
non-default switch cases and match arms, ternaries, null coalescing and boolean or
logical operators. Nested functions are scored separately. The check is part of
`composer quality` and requires the development dependencies.

Install the package as a development dependency:

```sh
composer require --dev it-pack/disenchant-it-command
```

It is intended for trusted development checkouts and CI, not deployment to production;
it is not a filesystem sandbox. Run untrusted contributions in an isolated environment
with appropriately restricted credentials.

The package requires PHP 8.5 or later and Symfony Console and Process. Local monorepo development
uses Composer path repositories; those are not a publication or release strategy.
In a standalone development checkout, the root manifest's three sibling path
repositories prevent Composer from resolving dependencies when those directories are
absent. As a temporary local-only workaround, remove the `repositories` array from the
checkout's `composer.json` before installing dev dependencies; do not commit that
checkout-specific edit. Composer can then resolve published sibling packages. The
architecture configuration falls back to `tools/phparkitect.php` when the monorepo QA
helpers are absent; keep that fallback in sync with the shared helpers. This workaround
is for developing this package as the Composer root, not for consumers, whose Composer
installation ignores dependency repository declarations.
The command package is published on Packagist, including version `0.4.0`. Released
versions differ from this checkout; verify their dependency constraints and supported
behavior before installing. Publication of 0.4.0 does not mean the full CLI plan is
complete or that this checkout's changes have been released.
After installing development dependencies, the executable can display help and version:

```sh
php bin/disenchant --help
php bin/disenchant --version
```

The planned process status categories are 0 for success, 1 for proposed changes in
check or dry-run, 2 for invalid usage or configuration, 3 for processing or output
failure, and 130 for interruption. Actual capability and verification status are
tracked in [`DisenchantIt/docs/CLI_TODOS.md`](https://github.com/it-pack/disenchant-it/blob/main/docs/CLI_TODOS.md);
the broader design is in [`DisenchantIt/docs/CLI_PLAN.md`](https://github.com/it-pack/disenchant-it/blob/main/docs/CLI_PLAN.md).
