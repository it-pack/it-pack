
---
<p align="center">
<img src="images/DisenchantIt-Vibraphonist-in-Indigo-Brass.png" alt="DisenchantIt-Vibraphonist-in-Indigo-Brass" style="width:25%;"/>
</p>

---
# DisenchantIt

> A library and SDK to find and replace magic scalar values in PHP.
> Finds and replaces magic scalar values in PHP code with constants or enums.

---
## Purpose

DisenchantIt helps you turn *magic* scalar values — most often bare string literals
or numeric literals used as type tags, keys, timeouts, sizes, status codes, enum-like
members, or configuration tokens — into explicit,
named constants (and, eventually, backed enums). It targets the exact anti-pattern
where the same literal is repeated across methods and classes, silently, with no single
source of truth.

It is deliberately a **library/SDK**, not a black-box tool: its pieces are plain,
composable objects (ports + adapters) so they can be embedded in an IDE plugin, a
refactoring bot, a test-time linter, or a future CLI — without the library dictating
the surrounding workflow.

### The hard rule

DisenchantIt **never** `require`s, `include`s, `class_exists()`s, or otherwise
executes/autoloads the PHP files it analyses or rewrites. Everything is pure
**source-text in, data-structure out**:

- Detection parses source into an AST and reads it; it does not load the class.
- Rewriting produces modified source text; it does not re-evaluate the file.

This is what makes it safe to run against a class that may already be loaded elsewhere
in the same process, and it is the precondition for rewriting without risking a
"Cannot redeclare class" fatal. Verifying that a rewrite did not break anything
(`php -l`, or running the project's own test suite against the working tree) is a
**separate process** concern and stays out of DisenchantIt's runtime.

## How it works

The work splits into two independent halves that are composed by the caller.

### 1. Detection (find the candidates)

- An AST-based scan (via `nikic/php-parser`) walks every string literal — and, when a
  naming hint is present, every numeric literal — in a file and records where it sits:
  class, method, line, and the **role** it plays (constructor arg, method-call arg,
  array key/value, comparison, branch value, enum backing value, …).
- A **candidate filter** drops literals that are clearly *not* magic values worth
  promoting — exception messages, `sprintf`/`printf` format strings, enum backing
  values, and anything that does not look identifier-shaped (prose with spaces or
  sentence punctuation is excluded). Numeric literals must additionally carry a
  recoverable naming hint (a variable/property name, an array key, or a trailing unit
  comment like `// ms`) and are excluded when trivial (`0`, `1`, `0.0`, `1.0`).
- Surviving candidates are **grouped by value**. Repetition across multiple sites is
  the strongest signal that a literal is "secretly an enum member" and should become a
  shared constant.

### 2. Replacement (place + rewrite)

- A **placement strategy** decides *where* a promoted value's constant should live:
  - `SameClassConstantStrategy` — all occurrences are in one class → a single
    `private const` on that class.
  - `PerClassConstantStrategy` — occurrences span several classes → each class gets its
    own same-named `private const` (no new shared abstraction is invented).
  - `CompositeConstantPlacementStrategy` — picks SameClass vs PerClass automatically based on
    whether the value spans one class or several.
- A **rewriter** applies the placements to source text:
  - `LineBasedRewriter` inserts the `private const` declarations (right after each
    class's opening brace) and replaces each literal occurrence with `self::CONST`,
    operating strictly per recorded line so untouched lines stay byte-for-byte
    identical. No AST reprinting, no third-party rewrite engine — formatting is
    preserved by convention.
- The **SemConv pattern** (OpenTelemetry-SemConv-inspired) layers on a shared,
  dependency-free `interface` that collects the same constants from across the whole
  scanned tree. Each class's local constant is then *aliased through* to the shared
  value (`private const string PATH = \Generated\SemConv::PATH;` for strings,
  `private const int MASK = \Generated\SemConv::MASK;` for detected numbers) — existing
  `self::PATH` call sites keep working unchanged; only the declaration line changes.

## Intended usage (library)

DisenchantIt is meant to be driven programmatically. Build the orchestrator
through the composition-root factory and call it on one PHP source string at a
time:

```php
use ItPack\DisenchantIt\Factory\DisenchanterFactory;

$disenchanter = DisenchanterFactory::create()->build();

$rewritten = $disenchanter->rewrite($code, minOccurrences: 2);

// Optional SemConv step: produces the rewritten class source AND a shared
// constant registry source (DisenchantResult).
$result = $disenchanter->rewriteWithSemConv($code, minOccurrences: 2);
// $result->code          -> rewritten class source, aliased to SemConv
// $result->semconvSource -> generated shared registry source
```

DisenchantIt works on a **single source string**; you decide how it walks a
tree, where results are written, and how the shared registry is accumulated.
For the full pipeline, placement strategies, SemConv configuration, multi-file
workflows, extension points, and current limitations, see
[`docs/USER_GUIDE.md`](docs/USER_GUIDE.md). Runnable, copy-pasteable demos —
including the magic-number examples `examples/12_magic_numbers.php` and
`examples/13_magic_numbers_semconv.php` — live in [`examples/`](examples).

> The public API is fronted by `DisenchanterInterface` (built via
> `DisenchanterFactory`) and the `Contract` ports. Treat the *capabilities* as
> stable; expect signature refinements until a `1.0.0` tag.

Detected literal `className` values and the corresponding placement and insertion
identities now use fully qualified names with a leading backslash, including global
classes (for example, `\Example` and `\App\Example`). This is an observable change
for SDK consumers that compare these values to short class names. Anonymous class
bodies are not candidates for rewriting because they lack a stable declaration name.

### Project Symbol Preflight

`ProjectSymbolInventory::validate()` optionally checks a caller-supplied map of
paths to proposed source strings before applying changes. Include unchanged,
excluded and dependency declarations needed to resolve every parent, interface
and trait. The check rejects missing relationships, duplicate types and
potential inherited or trait constant collisions, and enforces file, byte,
symbol and relationship-visit limits. It parses source without loading or
executing the analysed files.

`ProjectSymbolInventoryChangesInterface::validateChanges()` compares complete
original and proposed source maps. It validates both snapshots and rejects newly
introduced inherited constant collisions while permitting overrides that already
existed unchanged in the original snapshot. Changes to an existing override or its
inheritance path are rejected conservatively, even if they would be legal PHP. It
uses the same bounded, source-only analysis and does not replace compiler validation.

```php
<?php

declare(strict_types=1);

use ItPack\DisenchantIt\Adapter\Inventory\ProjectSymbolInventory;

$inventory = new ProjectSymbolInventory();
$inventory->validate($proposedSources);
$inventory->validateChanges($originalSources, $proposedSources);
```

This is an opt-in preflight, not part of `rewrite()` or a substitute for
verification. Anonymous types, duplicate short type names, direct `class_alias`
calls and repeated ancestry are rejected conservatively. Dynamic aliases and
declarations outside the supplied sources are not fully modeled.
The caller is responsible for a complete closed-world input and for validating
the final combined proposals before writing anything. Parsing is performed in the
calling process: input limits do not guarantee a particular peak memory usage or
runtime, so external resource limits remain appropriate for untrusted input.

### Explicit Scope

The default factory excludes relative paths under `tests/`, `fixtures/`, and
`var/`. To include them or configure path and literal exclusions, compose an
explicit scope and pass the same root-relative path to detection and rewriting:

```php
<?php

declare(strict_types=1);

use ItPack\DisenchantIt\Factory\DisenchanterFactory;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScope;

$scope = new DisenchantScope(includePaths: ['tests/**', 'fixtures/**', 'var/**']);
$disenchanter = DisenchanterFactory::createWithScope($scope)->build();
$candidates = $disenchanter->detect($code, 'tests/Example.php');
```

The default parser throws `ParseFailureException` for syntax errors. Its message
is generic, but its previous exception may contain sensitive source details.
An empty parse result is not a parse failure. Oversized source raises
`SourceTooLargeException`; unrelated failures are not converted to parse errors.

The scope controls the visitor's heredoc limit and the candidate filter. Its
`convertFqcnToClassConst` flag also selects the FQCN promotion target; there is
no separate flag to override it in this entry point. `DetectorFactory` likewise
provides `createWithScope()`. Namespace filters are not implemented and these
entry points reject non-empty namespace lists. Path filters use `fnmatch` on the
provided relative path; a missing path is treated as an empty string. A zero
heredoc limit means unlimited. Scope does not configure
naming policies, other promotion targets, or SemConv planning.

The local `DisenchanterFactory::create()` and `createWithScope()` factories also
accept named `flagSets` and `backedEnums` boolean arguments. Both default to `true`,
preserving the existing target order; set either to `false` to omit that target and
allow the remaining targets to handle matching candidates. `PromotionTargetFactory`
offers the same options. These arguments are not available in the published 1.3.0
SDK. The local backed-enum target replaces scalar usages with the case's `->value`
and only accepts string or integer groups of a single kind. Earlier published versions
may instead replace scalar usages with enum objects. Disabling these targets does not
guarantee every candidate can be rewritten: the local class-constant fallback throws
`MixedConstantGroupException` for groups containing different values or kinds rather
than replacing them with one value. The local rewriter also rejects conflicting
constant declarations planned with the same name within a class and rejects reuse of
an existing declaration unless its scalar token signature matches. It also throws
`TypeNameCollisionException` in dry runs and rewrites when a generated enum name
matches a type in the same source or another planned enum, case-insensitively. This
check is conservative across namespaces and does not inspect imports or other files.
Because insertion targets carry only a short class name, the local rewriter throws
`AmbiguousClassNameException` in dry runs and rewrites when multiple class-like
declarations in the source share that name, even across different namespaces.
Inherited and trait constants and other insertion collisions are not fully covered.
Review generated changes and run the target project's tests.

The local backed-enum target throws `UnsafeEnumPromotionException` for invalid or
reserved generated type names and for groups spanning different class names. The
latter restriction is conservative, including for classes in the same namespace;
the target does not have enough namespace identity to safely share the generated
enum. Imports and types in other files remain outside these checks.
Top-level insertion is rejected when non-whitespace follows the class closing brace
on the same line, including a namespace closing brace or a trailing comment.

The local rewriter uses the detected raw string token when replacing a literal, so
double-quoted and escaped spellings are not reduced to a generated single-quoted
spelling before matching. This fix and the collision checks are not part of the
published 1.3.1 release. The local rewriter throws `ReplacementMismatchException`
when a replacement span is out of range, a multiline needle is absent or a recorded
column does not match, including in dry runs. A missing single-line needle without a
column can still be skipped. `UnsafeInsertionException` rejects a class constant
insertion when the class opens and closes on the same line, has no closing anchor,
or has non-whitespace content following its opening brace on that line. This last
restriction also rejects comments on the opening line.
Missing opening anchors can still be skipped for cross-file artifacts. Closed-set
detection also retains occurrences outside a closed context when the same value
appears both inside and outside that context.

The local SemConv collector validates a restricted existing registry shape and
regenerates its source; it does not promise to preserve comments or arbitrary
user-authored content. Keep a separate checkpoint of registry files before merging.
SDK 1.3.1 has been published; verify the installed version and applicable fixes when
using these features. The CLI's registry integration remains a separate concern.

## Architecture (direction of travel)

The library is being shaped around Ports & Adapters:

- **`Contract`** — ports (interfaces) with no internal dependencies.
- **`Adapter`** — concrete implementations (e.g. the nikic-based detector, the
  line-based rewriter).
- **`Core`** — orchestration that depends only on ports.
- **`ValueObject`** — immutable carriers (detected literals, placements, config).
- Collaborators are supplied via **dependency injection using factories** (no inline
  `new`); factories are instantiated and expose a `build()` method.

This keeps every piece independently testable (mock the port) and lets the rewrite
engine be swapped (e.g. a future Rector-based adapter) without touching callers.

For a visual overview of the runtime — the 10 core components (Caller,
DisenchanterFactory, Disenchanter, Detector, Grouper, Resolver, Placement,
Rewriter, SemConv, Recorder), the primary rewrite path, the trust boundary
around the analysed source, and the external dependencies — see the
[DisenchantIt runtime architecture diagram](docs/diagram/disenchantit-architecture.html).

## Status

Maturing. The hexagonal, port/adapter layout is in place: detection, filtering,
naming, placement, line-based rewriting, and the SemConv collect + alias steps are
implemented behind `Contract` ports and `Factory` composition roots. Magic **numbers**
(numeric literals) are detected when a naming hint is recoverable and promoted to
typed constants (`private const int …` / `private const float …`) that preserve the
literal's raw source token. The public
API is fronted by `DisenchanterInterface` (built via `DisenchanterFactory`) and the
`DisenchantResult` value object. Expect signature refinements until a `1.0.0` tag.

- For capabilities, workflows, and current limitations: [`docs/USER_GUIDE.md`](docs/USER_GUIDE.md).
- For architecture, execution model, and roadmap: `docs/REFACTORING_PLAN.md`.

## Requirements

- PHP 8.4 or newer (the codebase intends to leverage readonly classes, property hooks,
  and lazy objects; the scan-result cache is a bounded content-keyed store rather
  than a WeakMap, so cross-call reuse does not depend on object lifetime).
- `nikic/php-parser` ^5 (detection).
- `nette/php-generator` and `rector/rector` are declared for future adapter work.
