# DisenchantIt Command Agent Guide

This guide applies to `src/DisenchantItCommand/` in the ItPack monorepo. Paths
and commands are relative to this package unless stated otherwise. Follow the
current task and higher-priority instructions first, the root `AGENTS.md` for
shared requirements, and this guide for package-specific concerns. The sibling
`../DisenchantIt/AGENTS.md` governs changes to the DisenchantIt library, not
this command package.

## Start Here

1. Inspect the worktree and preserve unrelated changes. Do not commit, tag,
   push, or publish without explicit authorization.
2. Read the affected contracts, implementation, tests, and documentation. Check
   `../DisenchantIt/docs/CLI_TODOS.md` and `CLI_PLAN.md` for planned work and
   decisions, but verify implemented behavior in the source and tests.
3. Make the smallest coherent change, with focused tests and documentation for
   behavior changes. Do not silently change security defaults, CLI behavior,
   domain semantics, or public contracts.
4. Run relevant checks and report failures, skips, compatibility impact, and
   checks not run. Ask before making an unauthorized material API, security, or
   execution-semantics decision. A review request alone does not authorize edits.

## Package And Scope

- Composer package: `it-pack/disenchant-it-command`; namespace:
  `ItPack\DisenchantItCommand`; executable: `bin/disenchant`. The current PHP
  constraint is `^8.5`; check `composer.json` for dependencies and scripts.
- This is an in-progress development tool for trusted checkouts and CI, not a
  production dependency or a filesystem sandbox. Installation is intended via
  `require-dev`; Composer keywords are a reminder, not enforcement.
- `detect` scans source read-only. `config:validate` and `config:explain` resolve
  configuration without scanning source; `init` creates configuration without
  scanning source. `check` reports planned changes without writing; `fix` applies
  them with a guarded, per-file atomic replacement.
- CommandIt, ConfigureIt, Symfony Console and Finder, and the DisenchantIt SDK
  are current integrations. Full optional RunIt integration is not implemented;
  keep optional integrations optional and consult the CLI plan before expanding
  cross-package contracts. Detection uses the SDK's `createWithScope()` API.
- The package has not yet been published according to `README.md`. Verify the
  actual release and split state before release work; local path repositories are
  a development mechanism, not proof of publication. Never publish without
  explicit authorization.

## Find The Right Context

| Need | Start with |
| --- | --- |
| Current capabilities, configuration, limits, and usage | `README.md`, `composer.json` |
| CLI roadmap and decisions | `../DisenchantIt/docs/CLI_PLAN.md`, `../DisenchantIt/docs/CLI_TODOS.md` |
| Configuration format | `schema/configuration.schema.json`, configuration implementation and tests |
| Programmatic command contracts | `src/Command/`, their implementations and tests |
| Architecture and quality rules | `phparkitect.php`, `phpstan.neon`, `composer.json` |
| Behavioral examples | `tests/`, `examples/` |

Existing plans, test counts, and historical quality results are not proof of the
current implementation. Do not invent missing documentation or contracts.

## Architecture And Design

- Keep the console and CommandIt integration thin: translate input and output at
  the boundary and delegate work through the existing use cases and ports. Keep
  filesystem and vendor-specific behavior in adapters. Follow the executable
  rules in `phparkitect.php` and inspect the architecture prose as well.
- Use DisenchantIt terminology and preserve its source-text safety rule: never
  execute, include, require, or autoload files being analyzed. Configuration is
  data, not executable PHP or a project bootstrap.
- Requests, results, diagnostics, and limits are currently provisional, not
  stable contracts. They still have consumers and tests: assess and document
  compatibility before changing them, and do not add interface methods casually.
- Use `declare(strict_types=1)`, native types, focused interfaces, composition,
  final classes, and readonly values where appropriate. Follow the existing
  factory and dependency-injection patterns; do not introduce speculative
  abstractions or mandatory integrations.
- Keep execution and observation vocabulary independent of telemetry vendors.
  Preserve the original operation failure if reporting or cleanup also fails.
  Do not silently discard failures or expose source data through telemetry.

## Safety And Configuration

- Preserve read-only behavior for detection and configuration inspection commands.
  Configuration creation belongs to the explicitly tested `init` workflow; any
  future source mutation belongs to explicit workflows, not detection.
  Relocating literals must not change program behavior.
- Respect the documented configuration precedence, per-field overrides,
  provenance, schema version, size limits, and path origins. Omitted lists and
  explicitly empty lists are different. Do not execute PHP configuration, search
  parent directories, or silently accept unsupported settings.
- Treat paths, exclusions, source text, literals, and diagnostics as potentially
  sensitive. Explanation redacts paths and arbitrary strings; detection reports
  paths, lines, and roles without literal values or snippets. Preserve the
  documented stdout/stderr and rendering contracts, and add negative privacy
  tests when changing projections or diagnostics.
- Preserve root-bound discovery, lexical validation, symlink and filesystem
  checks, explicit exclusions, deterministic ordering, deduplication, and resource
  limits. Do not add hard-coded directory exclusions or assume `vendor`, tests,
  or fixtures are always excluded. Test explicit selections and failure paths.
- Filesystem guards mitigate accidental misuse and ordinary changes, but are not
  race-proof containment against concurrent path or symlink replacement. Do not
  claim sandbox guarantees; use stable isolated checkouts and restricted
  credentials for untrusted inputs.
- Bound input sizes, traversal, findings, and output. Fail as documented rather
  than silently truncating. Benchmark changes affecting scan or rewrite
  throughput before claiming performance improvements.

## Tests And Quality

Inspect `composer.json` for current scripts and constraints. With package
dependencies installed, commands include:

```bash
composer validate --strict
composer test:unit
composer test:integration
composer test:acceptance
composer test
composer cs:check
composer analyse
composer architecture
composer lint:length
composer coverage
composer coverage:isolation
composer coverage:threshold
composer mutation
composer security:audit
composer quality
```

- Codeception is the test runner. Use focused Unit tests for behavior,
  Integration tests for cross-layer and filesystem wiring, and Functional or
  Acceptance tests for command behavior as appropriate. Include failure and
  security-negative cases; verify that tests never execute analyzed source.
- Use named data-provider cases for independently asserted variants rather than
  assertions in test loops. Setup, cleanup, and aggregate assertions may still
  need loops. For Codeception Unit tests use its data-provider attribute and
  verify dataset discovery.
- `composer coverage` measures Unit only; `coverage:isolation` checks attribution
  and `coverage:threshold` checks the generated report against 95%. Run coverage
  before the threshold check. The mutation script currently requires 70% MSI
  and covered MSI; inspect the manifest for changes instead of weakening gates.
- `composer quality` runs style, analysis, architecture, line length, tests,
  coverage, isolation, threshold, mutation, and the production dependency audit,
  in that order. A failure prevents later steps from running; report this
  accurately. The full audit is a separate script.
- `composer refactor:dry` checks Rector without applying changes; `refactor`
  applies them. Inspect automated edits and preserve pre-existing work. Do not
  disable architecture rules or regenerate baselines to conceal failures.
- Generated support files and reports are not normally source artifacts. Do not
  commit them accidentally or discard pre-existing changes. Package lockfiles
  are ignored in this monorepo; preserve local state and report dependency
  resolution failures when updating dependencies.

## Finish

Review the intended diff without reverting others' work. Update affected docs,
schema, examples, and plan decisions when applicable. Summarize changes, checks
run and not run, compatibility impact, and remaining risks. Never claim a check
passed without running it.
