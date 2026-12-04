# PHPStan Rules Inventory

Classification of the 22 rules extracted from RunIt, for the `it-pack/tools-phpstan` shared package.

---

## Legend

- **Mechanism**: Reusable analysis logic (AST traversal, scope filtering, etc.)
- **Policy**: Opinionated threshold, exemption list, or domain-specific check
- **Source Scope**: `src` (library), `tests`, `tools`, or configurable
- **Diagnostics**: `runit.*` identifiers (to be preserved or mapped)
- **Dependencies**: PHPStan APIs, ReflectionProvider, etc.
- **Tests**: Existing focused tests (RuleTestCase)

---

## Rule Classification

### 1. ForbiddenMixedTypeRule
- **Mechanism**: Checks FunctionLike nodes (ClassMethod, Function_, Closure, ArrowFunction) and Property nodes for missing type hints (implicit `mixed`)
- **Policy**: Forbids implicit mixed; explicit `mixed` allowed. RunIt-specific: "only class methods, functions and constructors must declare parameter types; inline closures exempt"
- **Source Scope**: Configurable via `srcRoot` (default `%cwd%/src`)
- **Diagnostics**: `runit.forbiddenMixed.implicitParam`, `runit.forbiddenMixed.implicitReturn`, `runit.forbiddenMixed.implicitProperty`
- **Dependencies**: AbstractSrcRule
- **Tests**: None found
- **Reusability**: High — generic "require explicit types" mechanism. The closure and arrow-function exemption is hardcoded, even when those node types are registered.

### 2. ForbiddenUnsafeTypeRule
- **Mechanism**: Uses TypeNode helper to detect `resource` type in parameters, returns, properties
- **Policy**: `resource` is the only forbidden type; other untyped types permitted
- **Source Scope**: Configurable via `srcRoot`
- **Diagnostics**: `runit.forbiddenUnsafe.param`, `runit.forbiddenUnsafe.return`, `runit.forbiddenUnsafe.property`
- **Dependencies**: AbstractSrcRule, TypeNode
- **Tests**: None found
- **Reusability**: High — generic "forbid specific type" mechanism. Policy (which type) hardcoded to `resource`.

### 3. NoVarRule
- **Mechanism**: Checks Property nodes for missing visibility modifier (var keyword)
- **Policy**: Requires explicit visibility (public/protected/private)
- **Source Scope**: Configurable via `srcRoot`
- **Diagnostics**: `runit.noVar`
- **Dependencies**: AbstractSrcRule
- **Tests**: None found
- **Reusability**: High — generic, no policy beyond "explicit visibility"

### 4. RequireExplicitStrictTypesRule
- **Mechanism**: Regex on source file content for `declare(strict_types=1)` at Namespace_ node
- **Policy**: Every library file must declare strict_types
- **Source Scope**: Configurable via `srcRoot`
- **Diagnostics**: `runit.requireStrictTypes`
- **Dependencies**: AbstractSrcRule
- **Tests**: None found
- **Reusability**: Medium — mechanism is simple regex; policy is strict. Limitation: only checks files with namespace declaration.

### 5. ExplicitForeachByRefRule
- **Mechanism**: Checks Foreach_ node for `byRef` flag
- **Policy**: Forbids by-reference iteration
- **Source Scope**: Configurable via `srcRoot`
- **Diagnostics**: `runit.explicitForeach.byRef`
- **Dependencies**: AbstractSrcRule
- **Tests**: None found
- **Reusability**: High — generic, no configurable policy

### 6. ForbidReflectionOnHotPathRule
- **Mechanism**: Checks New_ and StaticCall nodes for class names starting with "Reflection"; filters by hot-path namespace prefixes
- **Policy**: Hot-path namespaces are RunIt-specific (`ItPack\RunIt\Domain`, `ItPack\RunIt\Application\Runner`, `ItPack\RunIt\Application\Engine`)
- **Source Scope**: Configurable via `srcRoot`
- **Diagnostics**: `runit.forbidReflection.hotPath`
- **Dependencies**: AbstractSrcRule
- **Tests**: None found
- **Reusability**: Medium — mechanism (name-based reflection detection) is generic; policy (hot-path namespaces) is configurable via constructor.

### 7. RequireFinalRule
- **Mechanism**: Checks Class_ nodes for `isFinal()`, exempts abstract/anonymous/enum/interface
- **Policy**: All concrete classes must be final; exemptFiles list is RunIt-specific
- **Source Scope**: Configurable via `srcRoot`
- **Diagnostics**: `runit.requireFinal`
- **Dependencies**: AbstractSrcRule
- **Tests**: None found
- **Reusability**: High — mechanism generic; exemptFiles configurable.

### 8. NoMutableStaticPropertyRule
- **Mechanism**: Checks Property nodes for static
- **Policy**: Static properties are forbidden; use instance properties, class constants, or service-container bindings for shared immutable values. PHP does not support readonly static properties.
- **Source Scope**: Configurable via `srcRoot`
- **Diagnostics**: `runit.noMutableStatic.property`
- **Dependencies**: AbstractSrcRule
- **Tests**: None found
- **Reusability**: High — generic, no configurable policy beyond srcRoot

### 9. NoMutableStaticAssignmentRule
- **Mechanism**: Checks Assign/AssignRef nodes for StaticPropertyFetch target
- **Policy**: No assignments to static properties
- **Source Scope**: Configurable via `srcRoot` (registered for src in RunIt)
- **Diagnostics**: `runit.noMutableStatic.assignment`
- **Dependencies**: AbstractSrcRule
- **Tests**: None found
- **Reusability**: High — generic

### 10. ForbidArbitraryObjectSerializationRule
- **Mechanism**: Checks FuncCall nodes for `serialize`/`unserialize` function names
- **Policy**: Forbids arbitrary serialization; deterministic normalization required
- **Source Scope**: Configurable via `srcRoot`
- **Diagnostics**: `runit.forbidSerialization`
- **Dependencies**: AbstractSrcRule
- **Tests**: None found
- **Reusability**: High — generic mechanism; policy is the rule itself

### 11. ForbidDirectWallClockRule
- **Mechanism**: Checks FuncCall (time(), date(), etc.) and New_ (DateTime, DateTimeImmutable, DateTimeZone) nodes; allows configured directories/files
- **Policy**: Wall clock only in adapters + explicit allowlist; must use MonotonicClockInterface port
- **Source Scope**: Configurable via `srcRoot`
- **Diagnostics**: `runit.forbidWallClock.func`, `runit.forbidWallClock.new`
- **Dependencies**: AbstractSrcRule
- **Tests**: None found
- **Reusability**: Medium — mechanism generic; allowDirectories/allowFiles configurable; clock function/class lists hardcoded.

### 12. ForbidDomainImportsAdaptersRule
- **Mechanism**: Checks Use_ and GroupUse nodes for imports starting with `ItPack\RunIt\Adapter\`; exempts files under `src/Adapter/`
- **Policy**: Core layers (Domain/Contract/SDK/Application) must not import adapters
- **Source Scope**: Configurable via `srcRoot`
- **Diagnostics**: `runit.forbidAdapterImport`
- **Dependencies**: AbstractSrcRule
- **Tests**: None found
- **Reusability**: Low — highly RunIt-specific (namespace prefix, adapter directory). **Keep in RunIt**.

### 13. NoEmptyCatchRule
- **Mechanism**: Checks Catch_ nodes for empty stmts
- **Policy**: Empty catch blocks forbidden; must handle/report/rethrow
- **Source Scope**: Configurable via `srcRoot`
- **Diagnostics**: `runit.noEmptyCatch`
- **Dependencies**: AbstractSrcRule
- **Tests**: None found
- **Reusability**: High — generic, no configurable policy

### 14. RequireInitializedPropertiesRule
- **Mechanism**: Checks Class_ nodes for non-static, non-readonly, typed properties without default; scans for $this->property assignments in class
- **Policy**: Properties must be initialized (default, readonly, or assigned in constructor)
- **Source Scope**: Configurable via `srcRoot`
- **Diagnostics**: `runit.requireInitializedProperty`
- **Dependencies**: AbstractSrcRule, NodeFinder
- **Tests**: None found
- **Reusability**: High — generic mechanism; limitation: only checks $this->property assignments, not all initialization paths

### 15. RequireReadonlyForArtifactRule
- **Mechanism**: Checks Class_ nodes in `src/Domain/` for implementing artifact interfaces (ExecutionInterface, ActivityInterface, etc.); requires `readonly`
- **Policy**: Domain artifacts must be readonly; artifact interface list is RunIt-specific
- **Source Scope**: Configurable via `srcRoot` (but hardcoded to `src/Domain/`)
- **Diagnostics**: `runit.requireReadonlyArtifact`
- **Dependencies**: AbstractSrcRule
- **Tests**: None found
- **Reusability**: Low — highly RunIt-specific (artifact interfaces, Domain path). **Keep in RunIt**.

### 16. RequireInterfaceRule
- **Mechanism**: Checks Class_ nodes for implements clause; checks parent class interfaces via ReflectionProvider; supports exemptDirectories and exemptFiles
- **Policy**: Every concrete class must implement an interface; extensive RunIt-specific exemption list
- **Source Scope**: Configurable via `srcRoot`
- **Diagnostics**: `runit.requireInterface`
- **Dependencies**: AbstractSrcRule, ReflectionProvider
- **Tests**: `RequireInterfaceRuleTest.php` (focused, with fixtures)
- **Reusability**: High — mechanism generic; exemptDirectories/exemptFiles configurable.

### 17. ForbidLeadingBackslashReferenceRule
- **Mechanism**: Inspects original source token at FullyQualified node start position to detect literal leading backslash; exemptFiles configurable
- **Policy**: No inlined FQCNs outside `use` imports
- **Source Scope**: Configurable via `srcRoot` (registered for src and tests)
- **Diagnostics**: `runit.forbidLeadingBackslashReference`
- **Dependencies**: AbstractSrcRule
- **Tests**: `ForbidLeadingBackslashReferenceRuleTest.php` (focused, with fixtures)
- **Reusability**: High — generic mechanism; exemptFiles configurable.

### 18. ForbidSplObjectHashRule
- **Mechanism**: Checks FuncCall nodes for `spl_object_hash` function name
- **Policy**: Forbids spl_object_hash as cache key; use WeakMap
- **Source Scope**: Configurable via `srcRoot`
- **Diagnostics**: `runit.forbidSplObjectHash`
- **Dependencies**: AbstractSrcRule
- **Tests**: None found
- **Reusability**: High — generic mechanism; policy is the rule itself

### 19. ForbidElseRule
- **Mechanism**: Checks Else_ and ElseIf_ nodes; reports unconditionally
- **Policy**: Prefer guard clauses/early return/match over else/elseif
- **Source Scope**: Configurable via `srcRoot` (registered for src and tools)
- **Diagnostics**: `runit.forbidElse`
- **Dependencies**: AbstractSrcRule
- **Tests**: None found
- **Reusability**: High — generic mechanism; nodeType registration controls scope

### 20. MaxConstructorParametersRule
- **Mechanism**: Checks ClassMethod `__construct` for parameter count; exemptFiles configurable
- **Policy**: Max 16 parameters (RunIt threshold); exemptFiles list is RunIt-specific
- **Source Scope**: Configurable via `srcRoot`
- **Diagnostics**: `runit.maxConstructorParameters`
- **Dependencies**: AbstractSrcRule
- **Tests**: None found
- **Reusability**: High — mechanism generic; maxParameters and exemptFiles configurable.

### 21. ComplexityGuardRule
- **Mechanism**: Counts branch-bearing AST nodes (if/elseif/else, switch/case, loops, try/catch, ternary, coalesce, match, match arms) in ClassMethod
- **Policy**: Threshold 8 (RunIt-tuned regression guard); counts match arms individually
- **Source Scope**: Configurable via `srcRoot`
- **Diagnostics**: `runit.complexity`
- **Dependencies**: AbstractSrcRule, NodeFinder
- **Tests**: None found
- **Reusability**: High — mechanism generic; threshold configurable. Note: not standard cognitive complexity.

### 22. MemberOrderRule
- **Mechanism**: Ranks ClassLike members (trait use, constants, properties, constructor, static methods, instance methods); checks order and visibility within rank
- **Policy**: Canonical RunIt order (trait use → constants → properties → constructor → static methods → instance methods; public before protected/private within group)
- **Source Scope**: Configurable via `srcRoot`
- **Diagnostics**: `runit.memberOrder`
- **Dependencies**: AbstractSrcRule
- **Tests**: None found
- **Reusability**: Medium — mechanism generic; ranking policy is RunIt-specific but could be made configurable.

---

## Support Classes

### AbstractSrcRule
- **Purpose**: Base class for src-scoped rules; provides `isInSrc()` and `relativePath()`
- **Mechanism**: Uses `realpath()` and string prefix matching against `$srcRoot`
- **Limitation**: `relativePath()` assumes project root = `dirname($srcRoot)`; does not normalize symlinks in `$srcRoot`
- **Reusability**: High — generic src-scoping mechanism

### TypeNode
- **Purpose**: Traverses nullable/union/intersection type nodes to find `resource`
- **Reusability**: High — generic type AST traversal

---

## Summary: Shared vs RunIt-Only

| Rule                                   | Shared Package                         | RunIt-Only |
|----------------------------------------|----------------------------------------|------------|
| ForbiddenMixedTypeRule                 | ✅                                     |            |
| ForbiddenUnsafeTypeRule                | ✅                                     |            |
| NoVarRule                              | ✅                                     |            |
| RequireExplicitStrictTypesRule         | ✅                                     |            |
| ExplicitForeachByRefRule               | ✅                                     |            |
| ForbidReflectionOnHotPathRule          | ✅ (configurable hot paths)            |            |
| RequireFinalRule                       | ✅ (configurable exemptions)           |            |
| NoMutableStaticPropertyRule            | ✅                                     |            |
| NoMutableStaticAssignmentRule          | ✅                                     |            |
| ForbidArbitraryObjectSerializationRule | ✅                                     |            |
| ForbidDirectWallClockRule              | ✅ (configurable allowlist)            |            |
| ForbidDomainImportsAdaptersRule        |                                        | ✅         |
| NoEmptyCatchRule                       | ✅                                     |            |
| RequireInitializedPropertiesRule       | ✅                                     |            |
| RequireReadonlyForArtifactRule         |                                        | ✅         |
| RequireInterfaceRule                   | ✅ (configurable exemptions)           |            |
| ForbidLeadingBackslashReferenceRule    | ✅ (configurable exemptions)           |            |
| ForbidSplObjectHashRule                | ✅                                     |            |
| ForbidElseRule                         | ✅                                     |            |
| MaxConstructorParametersRule           | ✅ (configurable threshold/exemptions) |            |
| ComplexityGuardRule                    | ✅ (configurable threshold)            |            |
| MemberOrderRule                        | ✅ (policy could be configurable)      |            |

**Total shared: 20 rules | RunIt-only: 2 rules**

---

## Diagnostic Identifier Strategy

Preserve all `runit.*` identifiers for existing RunIt rules to avoid breaking RunIt's analysis baseline. New shared-package rules (if any) would use `toolsphpstan.*` prefix.

No identifier changes in this migration.
