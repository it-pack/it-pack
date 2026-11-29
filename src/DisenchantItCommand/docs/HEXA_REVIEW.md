# Hexagonal Architecture Review

## Remediation status

The findings below record the original review and its original line references;
they are historical, not a description of the current implementation. The
subsequent remediation introduced an injected scoped SDK factory, use-case and
request/result contracts, injected runtime service builders and collaborators,
and architecture fixtures for the SDK factory and invokable service boundaries.
Focused in-process console tests cover option errors and failure reporting.

The literal all-object construction requirement remains **unresolved**:
immutable messages, exceptions and the ultimate composition root still create
objects directly, and integration factories still assemble third-party objects.
No exemption or narrower policy has been approved by this remediation. The
architecture checks enforce the specific added boundaries, not universal
factory injection. Console rendering currently requires the concrete `Result`;
an alternative `ResultInterface` implementation is accepted by the handler but
not by the console projection.

Remediation verification on PHP 8.5.13: 543 tests and 1,126 assertions passed;
style, PHPStan and architecture checks passed. The production dependency audit
found no known advisories. Mutation testing completed with 68% covered MSI,
below the configured 70% minimum, and one mutant timed out. The original
coverage figures below were not remeasured after remediation. The full quality
pipeline timed out at Composer's default 300 seconds during mutation testing;
the mutation stage was rerun with an extended timeout and failed its threshold.

## Scope and assumptions

Reviewed on 2026-11-29. The project scope is `src/DisenchantItCommand` in the
monorepo: its production PHP, executable, configuration, and tests, plus the
directly relevant sibling interfaces and integration boundaries. Paths below
are relative to this package. Vendored implementations and other packages were
not comprehensively reviewed. The package is explicitly in progress; `check`
and `fix` are placeholders (`README.md:3-7`).

The requested construction rule is assessed literally: it includes objects
created in factories, data objects and exceptions, not only services. A
composition root necessarily needs an ultimate construction mechanism, so the
executable is identified separately rather than silently exempted. This review
distinguishes the practical architectural impact of constructing services from
that of constructing immutable data and exceptions; it does not assume an
exception to the stated rule. A service is an object that performs work or
integrates a framework, including invokable use cases; value objects and
exceptions are not classified as services. Framework entry points are assessed
separately from application-owned service interfaces.

Severity denotes review priority, not evidence of a production incident:
**high** means a significant architectural seam or an explicit requirement is
missing; **medium** means a narrower conformance or verification gap; **low**
means a limited or conditional concern. Recommendations are proposals, not
changes made by this review.

## Findings

### High: Detection bypasses an injectable SDK construction seam

`src/Command/DetectionUseCase.php:19-25,82-85` injects configuration,
discovery and reading ports, but calls the sibling SDK's concrete static
`DisenchanterFactory::createWithScope()` directly. This puts SDK construction
inside application logic, prevents replacing the detector independently in tests
or other compositions, and bypasses the optional recorder on the package's
`src/Factory/DisenchanterFactory.php:12-22`. That factory is not a drop-in fix:
its existing `build()` does not accept the per-request scope. Introduce an
injected detection or scoped factory port, implemented at the integration
boundary, preserving the current scope and optional recorder behavior.

The previously identified SDK version mismatch is resolved: the `^1.2`
constraint (`composer.json:30`) requires a release that includes
`createWithScope()`. Local path-repository tests do not establish compatibility
with every permitted release.

### High: Runtime services create collaborators without injected factories

The requested factory/builder policy is not satisfied, even apart from the
detection path:

- `src/Adapter/ConfigurationResolver.php:19,68-75` defaults to a concrete
  decoder and constructs ConfigureIt's document factory and pipeline internally.
  The decoder can be overridden, but the default path still creates it.
- `src/Factory/ResolvedSourceDiscoveryFactory.php:54-57` creates the filesystem
  adapter and three discovery components. Its own interface does not inject
  factories for those components; it executes at runtime with a supplied root.
- `src/Command/Registration.php:20,67-70` creates a command-definition builder
  and a handler-producing closure internally.
- `src/Console/Application.php:20-27` constructs projected command services;
  `src/Adapter/FinderDiscoveryFilesystem.php:74-79` constructs a Symfony Finder.
- `src/Adapter/ConfigurationJsonDecoder.php:22-24` defaults to a concrete
  validator, and `src/Factory/DisenchanterFactory.php:18-22` calls a concrete
  SDK factory rather than receiving its builder.

Inject the relevant collaborators or creation ports, or move their assembly to
an explicitly defined composition boundary. Some are legitimate integration
adapters and do not automatically constitute a hexagonal dependency violation;
they nevertheless conflict with the stated universal construction rule.
`bin/disenchant:32-75` itself constructs the object graph. A strictly literal
rule including the root would require an ultimate externally supplied creation
mechanism and does not explain where construction terminates.

The same literal rule also covers ordinary data and exceptions: for example,
`DetectionUseCase.php:83,100,109-121` creates a scope, findings, results and
diagnostics, and `src/Command/Request.php:27-45` creates validation exceptions.
These are additional noncompliant examples, not the same substitution risk as
service construction. Applying factories to every such object would add
substantial indirection; a narrower policy would require an explicit decision.

### Medium: Invokable services have no service interface

`src/Command/ConfigurationUseCase.php:12-22` and
`src/Command/DetectionUseCase.php:16-29` are concrete invokable services with
no `implements` declaration. Registration accepts a substitutable
`Closure(Request): Result` (`src/Command/Registration.php:17-18`), but a
closure is not an interface backing either class as required. Define an
appropriate use-case contract, or distinct contracts if their semantics differ,
and wire consumers to it. Constructor and public API changes should be
considered for existing users of these provisional contracts.

`Console/Application` and `Console/ProjectedCommand` are Symfony entry-point
adapters rather than ordinary application services; they extend framework types
and do not declare package-specific interfaces. If these adapters are intended
to be injected as services, they also need a meaningful interface under the
stated policy. Most inspected discovery, reader, configuration, registration,
handler and factory services do implement package or upstream interfaces.

### Medium: Architecture checks do not enforce all requested boundaries

`phparkitect.php:27-45` defines useful local layers, while `:241-256` forbids
RunIt dependencies in selected layers. However, the interface dependency
expression exempts external types (`:60-70`), and no corresponding rule
prevents the concrete sibling SDK factory dependency in detection. The
interface-backing expression skips magic methods (`:194-199`), so it does not
flag an interface-less invokable class. The configuration explicitly states
that static product creation is left to review (`:224-227`); no rule shown
enforces the broader injected-factory requirement.

`tests/Integration/ArchitectureRulesTest.php:14-25,39-43` exercises selected
local and RunIt boundaries, including an allowed integration edge, but not
these gaps. Add targeted negative fixtures and enforcement for the agreed
policy, including invokable services and forbidden concrete sibling
construction. Keep composition-root and value-object treatment explicit rather
than interpreting a passing architecture check as proof of universal DI.

### Medium: Coverage does not fully establish CLI behavior

The measured suite passes and exceeds the configured 80% line threshold
(`codeception.yml:19-29`), but `Console/Application` reports 14.28% line
coverage. CLI processes and other subprocesses are not necessarily represented
in the parent coverage report; low measured coverage is not proof those paths
are untested. Review subprocess coverage and add targeted application-level
tests for option handling, failure mapping and output paths where needed.

## Requirement assessment

| Requirement | Assessment |
| --- | --- |
| Hexagonal architecture | Partial: local boundaries and explicit ports exist, but detection directly constructs a sibling SDK implementation and checks do not guard that seam. |
| Ports and adapters | Partial: discovery, source reading and configuration have ports and adapters; the scoped detector creation seam is missing. |
| Interface for each DI service | Not met: the two invokable use cases have no interface; framework adapter classification is noted above. |
| No abstract classes | No package-declared abstract classes found in production `src/`. Framework ancestors and dependencies are outside this declaration scope. |
| Inject factories or builders for instantiation | Not met, including service collaborators, data objects and exceptions under the literal wording. The executable is the ultimate composition root, not an implicit exception. |

## Modern PHP assessment

The minimum supported runtime is PHP `^8.5` (`composer.json:26-33`), so all
features below are available at that minimum. Availability alone is not a
reason to introduce a feature.

| Feature | Assessment |
| --- | --- |
| Fibers | No issue found and no demonstrated benefit: detection is synchronous and CPU-oriented (`DetectionUseCase.php:89-103`). Fibers alone do not parallelize parsing or make filesystem calls asynchronous; an async runtime would need ordering, limits and failure semantics. |
| Weak maps and references | No issue found: no evident long-lived object-keyed metadata cache or ownership cycle justifies `WeakMap` or `WeakReference`. |
| Lazy objects | Conditional opportunity only: `bin/disenchant:45-55` already defers detection construction and detection builds its SDK after configuration and discovery. Profile startup before adding native lazy objects; deferred errors may alter behavior. |
| Property hooks and virtual properties | No issue found: constructor validation in `src/Command/Request.php:17-46` and `src/Command/Result.php:21-82` enforces cross-field invariants. Hooks or virtual properties add complexity and may change the public/reflection contract without a demonstrated gain. |
| Traits | No issue found: `src/Command/ReportMetadataValidation.php:7-19` already shares small stateless validation. No further extraction is justified by the reviewed code. |
| Readonly classes | No issue found: readonly is already broadly used. `Console/Application.php:18` and `Console/ProjectedCommand.php:30` extend mutable Symfony classes, so converting them to readonly is not a drop-in change. |

## Verification

Commands were run from the package directory using PHP 8.5.13:

- `php -d pcov.enabled=1 vendor/bin/codecept run -o 'paths: { output: /tmp/kilo }' --coverage --coverage-text --no-rebuild`: passed, 523 tests and 1,059 assertions; line coverage 85.58% (849/992), method coverage 43.58%, class coverage 27.27%.
- `composer architecture`: passed, 35 classes analyzed, no violations.
- The first attempted coverage invocation used an unsupported `--output` option and did not run; the command above is the successful run.

The coverage tool notes that remote coverage is not printed; subprocess coverage
may be absent. The checks cover the current local PHP and path dependencies, not
all Composer-permitted SDK releases. Full `composer quality`, mutation testing,
static analysis, style checks and security audit were not run for this review.
CodeRabbit was not run because executable provenance was not established; the
findings are based on independent source review and the checks above.

This document changes no public API or runtime behavior. Implementing the
recommendations may require constructor or contract changes; compatibility must
be assessed when those changes are designed.
