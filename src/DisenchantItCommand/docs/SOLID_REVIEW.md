# SOLID and DRY Review

## Scope and assumptions

Reviewed on 2026-11-29 against monorepo commit `2e550fa4`, with a clean
worktree before this document was created. The project under review is the
`src/DisenchantItCommand` package: its production code, executable, schema,
tests and directly relevant sibling interfaces. Paths below are relative to
the package. Other packages and vendor internals were not comprehensively
reviewed. The package is pre-alpha; `check` and `fix` are documented
placeholders, not unexpected defects.

Severity expresses the practical impact in this scope: **medium** identifies a
contract or maintainability problem with a concrete consequence; **low** is a
smaller or conditional improvement. Recommendations are proposals, not changes
made by this review. Do not deduplicate security checks merely because their
syntax is similar: discovery and reading operate at distinct boundaries and
must each defend their own filesystem operations.

## Maintenance and maintainability

### Medium: Detection conflates unrelated failure categories

`src/Command/DetectionUseCase.php:67-80` catches every `Throwable` from
discovery and reading and emits `DIC_PATH_INVALID`. Yet discovery throws the
same general exception type for an entry limit and an empty selection
(`src/Core/SourceDiscovery.php:44-47,62-64`), and the reader does so for a byte
limit (`src/Adapter/SourceReader.php:91-94`). Distinct `DiscoveryEmpty` and
`InputLimit` codes already exist (`src/Command/DiagnosticCode.php:12-14`). A
valid but oversized selection therefore looks like an invalid path, and an
unexpected implementation error is also mislabeled. The operation fails
closed, so this is diagnostic accuracy rather than partial-success behavior.

Introduce typed boundary failures or explicit outcomes, map expected path,
empty and limit failures separately, and map unexpected errors to an internal
diagnostic. Cover each mapping end to end without disclosing exception text.

### Low: Resolver failure handling differs by use case

The resolver contract does not specify exception categories
(`src/Contract/ConfigurationResolverInterface.php:9-21`).
`src/Command/ConfigurationUseCase.php:54-78` catches invalid-configuration and
runtime exceptions, whereas `src/Command/DetectionUseCase.php:61-65` also
catches other throwables as configuration-read failures. An injected resolver
throwing `LogicException` therefore escapes the former and is mislabeled by the
latter. The supplied resolver uses the expected categories, and the console
has an outer redacted error handler, so this chiefly affects programmatic
substitution and diagnosis.

Document expected failures and consistently distinguish unexpected internal
errors at the application boundary. Exercise a deliberately failing substitute.

### Low: Composition is hard to inspect and repeated in tests

`bin/disenchant:60-69` assembles the resolver and a deeply nested, root-bound
discovery pipeline in long expressions. The direct end-to-end setup repeats the
same composition (`tests/Integration/DetectionEndToEndTest.php:144-154`), and
other integration tests repeat resolver construction. This increases the chance
that a safety decorator or effective limit changes in one assembly but not
another. Existing executable subprocess tests do independently exercise real
CLI wiring, which reduces but does not remove that maintenance cost.

Consider a focused composition helper for the shared production discovery
assembly and a test-support helper for ordinary resolver setup. Keep direct
executable tests and deliberately different or failing compositions independent.

## SOLID principles

### Medium: A valid request contract can break detection error handling

`RequestInterface` permits any nullable string for `format`
(`src/Command/RequestInterface.php:20`). Detection checks the value but passes
the unvalidated request format to its failure constructor
(`src/Command/DetectionUseCase.php:36-64,120-122`); `Result` rejects formats
other than `text` and `json` (`src/Command/Result.php:32-35`). Thus a conforming
alternate request with `format = 'yaml'` can cause an exception while building
the intended error result, including when resolution fails before format
validation. `ConfigurationUseCase.php:54-77` instead falls back to JSON.

The concrete `Request` rejects that format before invocation, so the shipped
console path does not expose this particular case. To honor substitution at the
public use-case boundary, validate the error format or share a safe fallback
policy and test alternate request implementations with invalid, null, text and
JSON formats, including resolver failures.

### Medium: The result abstraction is not substitutable through the console

`UseCaseInterface::__invoke` promises a `ResultInterface`
(`src/Command/UseCaseInterface.php:7-9`), whose contract exposes command and
status (`src/Command/ResultInterface.php:7-10`). `Handler` accepts such a
result and wraps it for dispatch (`src/Command/Handler.php:37-44`), but
`ProjectedCommand` requires the concrete `Result`
(`src/Console/ProjectedCommand.php:145-158`) and subsequently needs rendering
fields such as configuration and diagnostics. A different conforming result
can work through programmatic dispatch but yields an internal error through
the console. This is a real contract gap even though both built-in use cases
currently return `Result` and their normal paths work.

Align the supported contract across the handler and projection: either define
a renderable result contract and use it consistently, or explicitly restrict
the use-case return contract while resolving the existing architecture rule
through an appropriate design decision. Test an alternate implementation
through both programmatic and console dispatch. Do not weaken an architecture
rule merely to make a type change pass.

### Positive boundaries and remaining scope

Configuration resolution, discovery, reading and scoped detector construction
are injected through ports (`src/Command/DetectionUseCase.php:19-27`). The
architecture checks include negative fixtures for concrete sibling factory
dependencies and interface-less invokable services
(`tests/Integration/ArchitectureRulesTest.php`). This supports dependency
inversion, but passing those checks does not establish all SOLID properties or
prove arbitrary implementations obey the same behavioral invariants. No
additional specific Open/Closed or Interface Segregation violation was
established beyond the contract gaps above.

## DRY and duplication

### Medium: Limits can drift between discovery and reading

The discovery factory contract and implementation repeat default limits
(`src/Contract/ResolvedSourceDiscoveryFactoryInterface.php:10-14`,
`src/Factory/ResolvedSourceDiscoveryFactory.php:23-28`), while detection
separately supplies per-file and total byte limits to the reader
(`src/Command/DetectionUseCase.php:72-78`). A future limit change can make one
stage admit inputs the other rejects. `src/Core/SourceDiscovery.php:13-21`
also enforces its own defaults and ceiling.

Represent the effective operational limits once and pass them to both stages;
preserve any independent SDK hard ceiling. Test exact boundaries and custom
limits, and assess compatibility of changing interface defaults.

### Medium: Configuration size is duplicated at separate boundaries

`src/Adapter/ConfigurationResolver.php:113-115` bounds the read to 262145
bytes and rejects more than 262144; `src/Adapter/ConfigurationJsonDecoder.php:18,27-30`
independently sets the same maximum. Changes to only one copy create inconsistent
file-backed and direct-decoder behavior. Share the limit value, but retain the
bounded read and independent decoder check. Test both boundaries independently;
using the production constant in every assertion could mask accidental changes.

### Medium: Path lexical policies overlap but are not identical

Similar checks occur in `src/Core/SourceDiscovery.php:300-310`,
`src/Adapter/FinderDiscoveryFilesystem.php:94-99` and
`src/Adapter/SourceReader.php:121-126`. Report paths instead reject Unicode
category `C` (`src/Command/ReportMetadataValidation.php:9-13`), while the
earlier lexical checks reject invalid UTF-8 and ASCII controls. A filename
containing a non-ASCII category-C character may therefore be discovered and
read but rejected when a finding is constructed, resulting in a path diagnostic
instead of a report.

Decide and document the intended filename policy; consider sharing only the
common lexical predicate, with explicit treatment for empty root paths and
report paths. Keep independent symlink, identity, containment and read checks.
Add cross-stage Unicode, invalid UTF-8, dot-component and length tests before
changing behavior.

### Medium: Format and capability rules are scattered

The allowed `text`/`json` formats appear in `src/Command/Request.php:43-45`,
`src/Command/ConfigurationUseCase.php:34-36,54-77`,
`src/Command/DetectionUseCase.php:57-64`, `src/Command/Result.php:34-35`,
`src/Console/ProjectedCommand.php:87-90` and the JSON schema. Command eligibility
is also repeated in `src/Command/Registration.php:35-38` and `Request.php:43-44`.
`ConfigurationExplanation.php:38-41` has a separate safe-value allowlist. The
invalid-format error drift above demonstrates the risk of inconsistent updates.

Centralize PHP-side format recognition and command capabilities where the
contracts genuinely match, and add schema/PHP and registration/request parity
tests. Retain independent input validation and the redaction allowlist; do not
make arbitrary configuration strings visible to avoid a duplicated condition.

### Low: Common test setup and subprocess plumbing recur

Discovery helpers repeat in `tests/Integration/PhaseTwoGateTest.php:136-142`
and `tests/Integration/ResolvedSourceDiscoveryTest.php:198-204`. Ordinary CLI
process setup and stream collection recur in `DetectionEndToEndTest.php:157-175`
and `ConfiguredDiscoveryConsoleTest.php:73-92`. Small test-support helpers
could make intent clearer and reduce wiring drift. Preserve working directory,
argument-array invocation, environment, separate stdout/stderr and exit status;
keep FIFO, failing-output and unusual-stream tests explicit.

## Verification and limitations

Executed in the package on PHP 8.5.13:

```sh
php -d pcov.enabled=1 vendor/bin/codecept run --coverage --coverage-html --coverage-xml --coverage-text --disable-coverage-php --override 'paths: { output: /tmp/kilo/disenchant-command-coverage }' --no-colors
composer architecture
composer analyse
```

The suite passed **543 tests and 1,126 assertions**. PCOV reported **90.00%**
line coverage (900/1,000), 46.91% method coverage and 27.27% class coverage.
Architecture analyzed 39 classes without violations; PHPStan analyzed 69 files
without errors. The coverage scope is `src/*`, excludes the executable and does
not establish branch coverage; subprocess execution is not necessarily included.
The checks use current local path dependencies, not every allowed published
version. Passing them is not evidence that the contract cases above are covered.

Full `composer quality`, style, mutation and security audit were not run for
this review. The prior architecture review records an earlier 68% covered MSI,
below the 70% threshold; that is historical, not a fresh measurement. The
CodeRabbit executable was found, but its installation provenance was not
established, so no CodeRabbit review was run. No production code or public API
was changed by this review.
