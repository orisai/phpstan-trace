# Recursive types (phpstan/phpstan-src#7257): impact on phpstan-trace, phpstan-nette, phpstan-spaghetti

**Update 2026-12-04:** the PR shipped in PHPStan 2.4.0. Checked against the release ([phpstan-2.4.md](phpstan-2.4.md)):
`class_exists('PHPStan\Type\RecursiveType')` holds; `__recursive<…>` parses outside stubs (no stub check), and
`__recursion<N>` refers to an outer binder. Two of the claims below no longer hold:
- an anonymous type describes as `__recursive<…>` at precise and cache level, and as `*RECURSION*` only at typeOnly and
  value, so it reads back;
- nested and mutual binders round-trip through `toPhpDocNode()`.

The skip-gated smoke fixtures now run unconditionally. Every other claim below holds as written.

Everything here comes from reading code. Nothing was run, and no repository was modified.

## Part 1: what the PR is

### State
I checked the state with `gh` on 2026-11-30.
- **Open, not merged, not a draft.** Author: ondrejmirtes. Base: `2.3.x`. Head: `recursive-type-aliases`.
- **Timing:** created 2026-11-30T05:30Z, last updated 05:32Z.
- **Review:** no reviews, comments or labels.
- **CI:** mostly green. Failures:
  - all "Benchmarks shard 1-10" and "Compare all shards";
  - PHPStan on windows-latest for PHP 8.2, 8.3, 8.4, 8.5 and 8.6.
- **Commits (4):**
  - `0ae4f5b3c` template union inference;
  - `886c8f0a9` RecursiveType;
  - `0664f1fba` self-referring aliases;
  - `8c3222707` built-in function signatures.
- **Release:** none. The latest release is 2.3.7 (2026-11-19). A merge into 2.3.x would most likely ship in a 2.3.x patch release; that is an inference.
- **Docs:** the PR has no documentation or website changes.
- **Issues it closes:** phpstan/phpstan#3006 (recursive template types, open since 2020) and #4637 (recursive type aliases, open since 2021).

### Meaning and syntax
- **Recursive type aliases:**
  - self-referring: `@phpstan-type Selection array<string, true|Selection>`, `Json null|bool|int|float|string|array<Json>`, `Node array{value: int, children: list<Node>}`;
  - mutual: `Even array{next: Odd|null}` with `Odd array{next: Even}`;
  - imported through `@phpstan-import-type`;
  - global `typeAliases`, handled in `UsefulTypeAliasResolver::resolveGlobalTypeAlias`.
- **Anonymous recursive types:** `__recursive<array<string, string|__recursion>>`, where `__recursion` binds to the innermost `__recursive`. The PR body calls this "an undocumented stub-only syntax". However, the code in `TypeNodeResolver::resolveGenericTypeNode`/`resolveRecursiveTypeNode` (diff lines 64-117) does not check for a stub. It therefore parses in every PHPDoc and through `TypeStringResolver`.
- **Guard requirement:** the reference must sit under an array, iterable, generic object, shape or callable (`RecursiveType::isGuarded`). `A = A|int` and `Ping = Pong, Pong = Ping` are still reported as "Circular definition" (`LocalTypeAliasesRuleTest`). An unguarded `__recursive<int|__recursion>` is an ErrorType ("unresolvable type").
- **What was an error before:** `RecursiveTypeAlias`, which used to be `*ERROR*`, is now `array<RecursiveTypeAlias>` (`tests/.../nsrt/type-aliases.php`).

### Representation
- **New classes:**
  - `PHPStan\Type\RecursiveType implements CompoundType`, with the fields body, id and name (diff 327-833);
  - `RecursiveTypeReference implements CompoundType`, with id, name and a binder (diff 834-1027).
- **Not `@api`:**
  - Neither class is marked `@api`.
  - Both use `LateResolvableTypeTrait`, but neither implements the `LateResolvableType` interface. As a result, `TypeUtils::resolveLateResolvableTypes` and `instanceof LateResolvableType` checks leave them alone.
- **Ids:** an alias uses its class-scoped name; `__recursive` uses `#<depth>`.
- **Cyclic object graph:** when a RecursiveType is created, every reference in its body is bound to that RecursiveType.
- **Unfolding:** the RecursiveType is unfolded one level on demand (`getResult()`/`unfold()`). There is no unrolling depth.

### Operations
- **Structural methods stop at the reference.** These are `describe`, `equals`, `traverse`, `traverseSimultaneously`, `generalize`, `toPhpDocNode` and `getReferencedClasses`. `TypeTraverser::map` therefore terminates.
- **Value methods answer from the body unfolded once, with the RecursiveType itself in place of the references.** These are all the trait methods: `getIterableValueType`, `getOffsetValueType`, `getConstantArrays`, `getArrays`, `isArray`, and so on.
  - So `getIterableValueType()` of `Json` contains `Json` again.
  - A hand-written descent with no visited set or depth cap never ends. Core's own `NestedArrayLeaves` (diff 268-326) uses a visited list compared with `equals()` for exactly this reason.
- **Comparisons are coinductive.** `isSuperTypeOf`, `isSubTypeOf`, `accepts`, `isAcceptedBy`, `equals`, `inferTemplateTypes` and `isGreaterThan*` work like this:
  - static assumption stacks keyed by `spl_object_id`;
  - an "assume it holds" answer for a pair already being compared;
  - memoisation only for results that did not depend on an outer assumption.
- **Other operations:**
  - `getFiniteTypes()` returns `[]`.
  - `generalize` generalises the body.
  - `TypeCombinator`, `ArrayUnion` and `widen` never merge a RecursiveType with other arrays.
- **`describe()` output:**
  - At `precise`, `typeOnly` and `value` levels, an alias describes as its body with the inner reference shown by the alias name, e.g. `array<string, Selection|true>`.
  - An anonymous type shows `*RECURSION*` at the point where it repeats.
  - Only the `cache()` level is unique: `__recursive<…>` with references written as `Name#Class::Name` or `__recursion#n`.
  - So a precise description is not an identity. It also does not read back:
    - outside the declaring class, the alias name resolves to a class;
    - `*RECURSION*` is not valid syntax.
- **`toPhpDocNode()`:** gives `__recursive<body>` with `__recursion`, which does read back. Every reference prints as `__recursion`, so nested binders or mutual aliases (Even/Odd) can read back as a different type.
- **Robustness test in the PR:** `RecursiveTypeTest::testEveryMethodReturns` calls every `Type` method, plus `TypeCombinator` and `TypeUtils`, on 10 recursive types. It does this so that "an extension reading them through the API cannot hang".
- **Serialisation:**
  - The object graph is cyclic: RecursiveType → body → reference → binder.
  - `serialize()` handles cycles; `var_export` and `json_encode` do not.
  - The lazily filled `$result` property means that two equal instances may serialise to different strings.
- **Built-ins that now use recursive types:**
  - `filter_var(nested, …, FILTER_REQUIRE_ARRAY|FILTER_FORCE_ARRAY)` returns one;
  - the parameter types of `mb_check_encoding`, `mb_convert_encoding` and `compact`;
  - the leaves passed to the `array_walk_recursive` callback.
  - `json_decode`, `parse_str` and the superglobals are deliberately unchanged.

### What changes for extension authors
- There is no new `@api`.
- The `Type`, `TypeTraverser` and `VerbosityLevel` signatures do not change.
- The behaviour changes are these:
  1. Types can now contain themselves, so value-method descents need a guard.
  2. Precise descriptions may contain an alias name or `*RECURSION*`.
  3. A type no longer round-trips through describe → `TypeStringResolver`.
  4. Former `*ERROR*` aliases become real types.

## Part 2: the three packages

**Supported range:** all three require `phpstan/phpstan ^2.3.6` and PHP 7.4-8.6.
- CI has lowest profiles (`--prefer-lowest`, which means 2.3.6).
- phpstan-nette `docs/internals/supported-versions.md:29` lists the floor as 2.3.6 and the newest tested as 2.3.7.
- The ruling in `design-rulings.md:292` is to raise the floor rather than branch at runtime.

**Version gating today:**
- PHPStan features:
  - `method_exists`: `phpstan-trace/src/Support/BootstrapFilesLoader.php:53`;
  - a string class compare: `phpstan-nette/src/Forms/Cache/TypeCanonicalizer.php:84-88`;
  - `method_exists($type,'getTypes')`: same file, line 113.
- Packages: `NetteInstalledVersions`/`ProjectInstalledVersions` + `version_compare`, e.g. `FormValuesMappedTypeRule.php:637-663` and `LatteVersionAdapterFactory.php:40`.
- The PHPStan version also goes into cache salts (`FormsCodeVersion.php:103-111`, `LatteCodeVersion.php:33`, spaghetti summary salt), so upgrading PHPStan invalidates the stores.

**Gated use:** using the feature would mean either a string or `class_exists('PHPStan\Type\RecursiveType')` check in the `TypeCanonicalizer` style, or raising the floor once a release ships it. Most of the fixes below need neither, because they use only the Type API.

### (a) Self-referential structures and how each is cut
| Structure | Cut today | Would a recursive type help? |
|---|---|---|
| FormShape (containers, replicator rows) | Immutable finite tree (`FormShape.php:63-96`); depth 8 in `FormShapeProjection::container` (:364-372) and `RecursionCtx::DEPTH_CAP=8` (`ContainerModel::walk/classHop` :708-790, 962-1036) | No as modelled. `FormShapeType`, `FormReplicatorType` and `FormMappedValuesType` are non-generic `ObjectType`s around a `FormShape` value object, so TypeTraverser cannot put a reference inside them. `FormValuesObjectShapeType::traverse()` is inherited and rebuilds as a plain `ObjectShapeType`. |
| Self-replicating replicator rows (comment or category trees) | `UnknownReason::CYCLE` (`TracedFormShapes::answerOnce` :1121), `NON_ENUMERABLE_CLOSURE`, `TRACE_BUDGET` (MAX_BODY_ENTRIES=4096) | Yes, in principle, for the `getValues()` array only (`FormValuesProjector::projectArray` :106-150), e.g. `__recursive<array{text: string, replies: array<int\|string, __recursion>}>` instead of an unsealed shape with mixed. Cost: a back-reference node in FormShape and a cycle cut in about 7 FormShape walkers (ShapePath, FormShapeProjector, `FormShape::describe`, `TypeCanonicalizer`, ComponentShapeRenderer, `FormWriteAccessRule::checkShape`, `FormValuesMappedTypeRule::validate`), plus a non-`@api` class. Such forms are rare. |
| Component tree / tree menus (a control that creates a child of its own class) | Nominal: `new ObjectType($childClass)` (`ComponentReadTypeResolver.php:268-276`) | Nothing to gain. |
| `ComponentAdds` 'dims' fixpoint (`ComponentAdds.php:3620-3643`, 8 rounds, then mixed) | Mixed after 8 rounds | Possibly (speculative): with a recursive alias on tree data, the fixpoint converges (equals is coinductive and union keeps the type). This comes for free, with no code. |
| Latte self-include | `ContextResolver::resolveContextsTracked` cut edge, reported as `includeCycle`; `DEPTH_CAP=16` | No. The cut feeds no types. |
| Recursive `{define}` blocks | Param typed from its own type, `{varType}` or narrowing capture; otherwise mixed | It already works when the param is typed with a recursive type (global alias or `__recursive`). |
| trace: OpenQuestions CYCLE, `Composer::withinBudget` (MAX_DEPTH 64, MAX_BODY_ENTRIES 4096), `recursionCut` | Object-identity sets and reachability | No. These are not values. |
| spaghetti `IncludeGraph::findPlainCycles` / `includeCycle`, `MaxGraphRounds=4` | Environment of variable descriptions | No. A cycle answers with a variable environment, not a value. PHPStan infers no recursive types from loops either. |

### (b) Places that walk or compare types
**Termination: no hang in the default configuration.**
- Every `TypeTraverser::map` stops at the reference: `ScopeValueTyper::describe`, `TypeDescriptions::describe`, `HeaderOutputTagRule::isUnresolvable`, `FieldValues.php:269`, `VarTypeExpressionChecker:148`.
- `TypeCanonicalizer::canonicalize` returns a RecursiveType unchanged, because RecursiveType has no `getTypes()`.
- `FormWriteAccessRule::checkShape`, `FormValuesMappedTypeRule` and the trace and DI reads either follow the finite FormShape or take a single step.

**One possible infinite loop:** `phpstan-nette/src/Latte/Rule/VarTypeExpressionChecker::isValidSuperType` (:142-189).
- It recurses on `getIterableValueType()` of both sides.
- `$depth` is passed along but is never compared against a cap.
- The only stops are an `equals()` of a type with its own value type (:177) or a side that is not iterable.
- An alternating type with no non-iterable member loops forever, e.g. `R = list<list<R>>` against itself.
- It is reached only when `reportAnyTypeWideningInVarType: false`; with the default `true` it returns at :144-145.
- In practice the risk is low (it needs degenerate types), but it is a real loop.

**Wrong types (a regression, not a hang).** These are describe → scope-less `TypeStringResolver` round trips.
- **`phpstan-nette` `Latte/Bridge/Tracing/ScopeValueTyper::describe` (:214-262) and `::parse` (:272-279):**
  - It filters out `*`, so anonymous recursion becomes `mixed`: sound, but less precise.
  - A class-local alias passes the filter, and there is no check that the parsed result is a supertype. For example, `list<array{title: string, children: list<Item>}>` reads back with `Item` as `ObjectType('Item')`.
  - Effects:
    - false positives in templates from the second level down;
    - a wrong `@param` in compiled templates (`DeclarationInjector`);
    - possible false `includeTypeMismatch` errors (`IncludeContractChecker` :557-571).
  - The result is cached in `LatteAnalysisCache`, so `FORMAT_VERSION` (:82) must be bumped on a fix.
- **`Latte/Declarations/TypeDescriptionUnion::of()` (:53-77):** the same alias-name problem.
- **`Latte/Rule/LatteEdgeScopeCollector::describeCapped()` (:196-201):** has only a length cap and no `*` filter, so `*RECURSION*` or an alias name can end up as `@param` text. This is in the opt-in narrowing feature.
- **`phpstan-spaghetti` `Summary/TypeDescriptions::describe()/resolve()` (:35-89):** sound, because it has a supertype guard and falls back to `'mixed'`. But:
  - anonymous types and class-scoped aliases become `'mixed'` at the include boundary (`IncludeContexts::derive` :85, `SummaryBuilder::exit` :1633);
  - with a global `typeAliases` alias the description grows by one unfolding on each hop. This is because a named RecursiveType describes as its unfolded body, and the re-parsed union describes one level deeper. As a result:
    - context keys and the walk cache lose hits (`SummaryBuilder.php:932`, `:1005`, `IncludeContexts.php:90`);
    - the `!==` compare at `SummaryBuilder.php:1611` sees a change where there is none.
  - It is bounded by include depth.
- **Precise description used as an identity:**
  - `FormShapeType::describe(cache)` hashes `sha1($shape->describe(precise))` (`FormShapeType.php:142-145`).
  - The same applies to `FormShapeType::equals/sameShape` (:116-135), `FormReplicatorType::equals/describe` (:216-233), `FormMappedValuesType::equals` (:28-37) and `ContainerValueExtension::type()` (Dic, :164-167).
  - Two differently-bound recursive types with the same name or printed body would collide in PHPStan's isSuperTypeOf and union caches. The probability is low.
  - By contrast, `FieldRecord::withWritten` already keys by `cache()`.
- **`ClassProfiles::atoms()` (`Component/Adds/ClassProfiles.php:108-185`):** unwraps only `LateResolvableType`. A RecursiveType member is a CompoundType, so it gets "cannot tell", which counts as "may be any object". This loses precision: a recursive array alias can now count as a possible container.

**Serialisation: no Type objects are var_exported or JSON-encoded anywhere.**
- trace and spaghetti stores hold strings and arrays, unserialised with `allowed_classes=false`.
- The phpstan-nette `FormShapeCache` (`:266`, `:363`) and the `serialize()`-based dedup keys (`SlotInterner.php:21`, `TracedFormShapes.php:662`, `FieldValues.php:104`) do serialise Type graphs. That is safe with cycles, but the lazily filled `$result` can cost dedup hits.

### (c) Own Type classes
- **phpstan-trace and phpstan-spaghetti:** none.
- **phpstan-nette, all `ObjectType` subclasses unless stated.** None overrides `traverse`, `traverseSimultaneously`, `accepts`, `toPhpDocNode` or `generalize`.

| Class | Overrides | Child types / state held |
|---|---|---|
| `FormShapeType` | offset methods, `isSuperTypeOf`, `equals`, `describe` | FormShape |
| `FormReplicatorType` | offset methods, `equals`, `describe` | child `innerRow` FormShapeType built in the constructor |
| `FormControlType` | `equals`, `describe` (class name at every level, including cache) | child `getValueType`, not traversed |
| `FormMappedValuesType` | `equals` | FormShape |
| `FormValuesObjectShapeType` (extends `ObjectShapeType`) | about 15 methods | property Types; inherits `traverse()`, which downgrades it to a plain `ObjectShapeType` |
| `Dic/Type/ContainerMissingServicesType` | `describe`, `equals`, `isSuperTypeOf` (delegates CompoundType to `isSubTypeOf`) | `list<string>` |

- None computes child types lazily.
- All of them sit outside RecursiveType bodies, so recursion cannot pass through them.
- Pre-existing issue: `FormControlType::describe(cache)` gives two instances that differ only by value type the same cache key.

### (d) PHPDoc the packages parse
**phpstan-nette forms tags.** Tags: `@form-read-type`, `@form-write-type`, `@form-choice`, `@form-rule-cast`, `@form-read-by-arg`.
- All go through `TypeStringResolver::resolve($s)` with no NameScope: `ControlAnnotationValueTypeReader.php:220, 242, 289, 318-319, 506, 510` and `ControlAcceptedTypeResolver.php:94-95`.
- Global aliases and `__recursive<>` resolve.
- Class-local and imported aliases never resolve, recursive or not.
- The tag regexes capture `\S+`, so a type containing a space is cut short. This is pre-existing.
- `@form-adds` and `@form-replicator` carry only parameter names and class names, no types.

**phpstan-nette Latte.**
- `{templateType}` property `@var`: `PropertyTypeResolver` + `PhpDocTypeQualifier` + a hand-rolled `ClassNameScope`. An alias is qualified as a class on purpose (`docs/internals/latte.md:247-249`).
- `{varType}`, `{var}`, `{parameters}` and `{define}` types are written verbatim into the compiled class, which is in the global namespace with no imports. Only global aliases and `__recursive` resolve there.
- PHP renderer inline `@var` (`AssignedValueTyper:860`) uses `FileTypeMapper` with the class scope, so class aliases, recursive ones included, resolve there. The result is then degraded by `ScopeValueTyper::describe` as described in (b).

**phpstan-spaghetti.**
- Header `@var`: `HeaderTypes::inputs` (:42-48).
- `@var-out` and `@var-optional`: parsed by `SourceFacts::tagged` (:343-372) and printed as a TypeNode string. Then resolved by `FileTypeMapper::getResolvedPhpDoc(file, null, …)` in `HeaderTypes::outputs` (:68-74) and `HeaderOutputTagRule` (:89-95).
- After that, everything goes through `TypeDescriptions`.
- Scripts have no class, so only global aliases and `__recursive` can appear.

**phpstan-trace:** parses no PHPDoc.

### (e) Opportunities beyond structures
- **Keep recursive types across description round trips** in `ScopeValueTyper`, `TypeDescriptionUnion` and `TypeDescriptions`. Today they end as `mixed` or, in the Latte case, as a wrong type. Example: a menu or category tree passed to a template and into a recursive `{define}` or an included partial would stay typed at every depth.
- **Recursive `getValues()`** of self-replicating replicators. See (a): this is expensive.
- **'dims' convergence** comes for free.
- Nothing else that the packages report as open is a value a recursive type could describe.

## Part 3: recommendation

### 1. Must do (robustness, regardless of adopting the feature)
These need no version gate: they use only the Type API and `instanceof` checks against stable classes.
1. **Loop guard in `VarTypeExpressionChecker::isValidSuperType`.**
   - Fix: cap `$depth` (for example at 8, then fall back to `isSuperTypeOfVarType`), or keep a visited list compared with `equals()`.
   - Test: a Latte fixture with `reportAnyTypeWideningInVarType: false` and the global alias `typeAliases: {R: 'list<list<R>>'}` (or `__recursive<list<list<__recursion>>>`). Use `{varType R $x}` with `$x` of type R and assert that the run finishes. Use the PHPUnit timeout or `set_time_limit`.
2. **Supertype guard in `ScopeValueTyper::describe`** (and in `TypeDescriptionUnion::of`, plus a `*` filter or guard in `LatteEdgeScopeCollector::describeCapped`).
   - Fix: accept a description only if `TypeStringResolver` reads it back as a supertype of the original, as spaghetti's `TypeDescriptions` already does. Otherwise use `mixed`. Bump `LatteAnalysisCache::FORMAT_VERSION`.
   - Test: a presenter with `@phpstan-type Item array{title: string, children: list<Item>}` assigns `@var list<Item>` to the template. The template reads `$child['title']` two levels deep. Assert that no error is reported and that the compiled `@param` is not `…list<Item>…`.
   - On 2.3.6 the alias is circular, giving `*ERROR*` and then mixed, so this fixture must pass on both versions.
3. **Stable spaghetti descriptions for global recursive aliases.**
   - Fix: in `TypeDescriptions::describe`, also try `(string) $type->toPhpDocNode()` behind the existing supertype guard, and prefer it when the precise description changes on a round trip. Alternatively, compare with `equals()` instead of `!==` at `SummaryBuilder.php:1611`.
   - Test: a unit test asserting `describe(resolve(describe(T))) === describe(T)` for `T` = a global `Json` alias. Add a 3-file include chain with a header `@var Json $config` and assert one context key per file.
4. **Cache-level identity in form types.**
   - Fix: hash `shape->describe(VerbosityLevel::cache(), true)` instead of `precise()` in `FormShapeType.php:143`, `FormReplicatorType.php:232`, `FormShapeType::sameShape/equals` and `FormMappedValuesType::equals`.
   - Test: two classes that each declare `@phpstan-type Tree` with different bodies, each used as a `setDefaultValue` type in a form. Assert distinct cache descriptions. This only gets meaningful with the PR.
5. **`ClassProfiles::atoms()` precision.**
   - Fix: before returning "cannot tell" for a CompoundType, answer "no atoms" when `$type->isObject()->no()`. This needs no gate.
   - Test: a component factory parameter typed with a recursive array alias must not be treated as a possible container.
6. **A cross-cutting smoke fixture per package**, in the spirit of the PR's `RecursiveTypeTest`.
   - Pass a recursive alias through each entry point: form default, mapped DTO property, template variable, `{varType}`, script header `@var`/`@var-out`, and a `filter_var(..., FILTER_REQUIRE_ARRAY)` result exported from an included script.
   - Assert termination and stable output.
   - Skip it unless `class_exists('PHPStan\Type\RecursiveType')`, so the 2.3.6 lowest profiles stay green. It runs against `2.3.x-dev` until a release.

### 2. Worth adopting
- **Item 3's `toPhpDocNode()` candidate, applied to `ScopeValueTyper` and `TypeDescriptionUnion` too.**
  - This keeps recursive types precise through templates, includes and compiled `@param`, instead of `mixed`.
  - Size: about 20-40 lines per site, plus tests. No gate is needed.
  - Risk: it depends on the `__recursive` syntax staying parseable outside stubs. The PR calls that syntax undocumented and stub-only, but does not enforce it.
- **Nothing else needs code:** `setDefaults()` with recursive shaped data, DTO properties and the 'dims' fixpoint benefit automatically.

### 3. Not worth it
- RecursiveType over FormShape or the custom form types. They hold no child Types, so a reference cannot be placed in them. Self-replicating replicator `getValues()` would need a back-reference node and a cycle cut in about 7 walkers, plus a non-`@api` class, and the case is rare.
- Include cycles (spaghetti and Latte), trace OpenQuestions cycles and budgets. They answer about reachability or environments, not values.
- Component trees are already nominal.
- Template-class-local aliases in Latte declarations are not solved by this feature. That would need `FileTypeMapper` or an import mechanism.

### Unknown because the PR is not final
- Whether it merges, into which release, and whether a later revision gates `__recursive` to stubs. That would break the `toPhpDocNode()` round-trip approach; the fallback would be `mixed`.
- Whether the classes become `@api`.
- Whether `describe()` formats (`*RECURSION*`, alias name at precise level, cache-level `Name#id`) change.
- The performance effect: the benchmarks failed on this PR, and the cause was not examined.
- Whether `ObjectShapeType::traverse` or other core types change, which affects `FormValuesObjectShapeType`.

### Side finding (unrelated to the PR, not verified)
`TracedFormShapes::tracedRow` appears to have no re-entry guard for a method row factory that registers itself again (`[$this,'buildRow']` inside `buildRow`). No fixture covers this case, and it may be a pre-existing infinite recursion.
