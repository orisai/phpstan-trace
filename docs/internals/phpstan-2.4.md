Maintainer documentation; the user-facing guide is ../../README.md.

# PHPStan 2.4.0: what changes for phpstan-trace, phpstan-nette and phpstan-spaghetti

This study is shared by the three packages. PHPStan 2.4.0 was released on 2026-12-04 together with PHP-Parser 5.10.0.
The findings come from the release notes and from diffing the sources of the 2.3.7 and 2.4.0 phars. Everything
reported as running was run on 2.4.0.

**Recommendation: raise the floor to `phpstan/phpstan ^2.4.0`** (and `nikic/php-parser ^5.10.0` for development) in
all three packages. Done here in `a710fff`; the dependents raise theirs in parallel. Reasons:
- nothing the packages use was removed;
- recursive types (#7257) now exist and have to be handled anyway;
- the lowest profiles then test the release the code is written against.

No supported-versions note in this repository names the old floor. The profiles keep their meaning: `lowest` and
`php74-lowest` now resolve 2.4.0. The CI matrix names no PHPStan version.

## What changed that matters

| Change | phpstan-trace | phpstan-nette | phpstan-spaghetti | Action |
|---|---|---|---|---|
| Recursive types and self-referring aliases shipped (#7257): `PHPStan\Type\RecursiveType`, not `@api` except `RecursiveType::create()` | No hand-written descent in `src/`; every type read goes through the Type API | Depth cap, `readsBack` and cache-level identities already done (f485559c); gaps below | Every descent goes through `TypeTraverser::map`; descriptions round-trip (below) | Smoke fixture here, now running (`ScopeFeedTest::testRecursiveTypesPassThroughEveryTypeReadingPoint`); dependents: see their sections |
| `__recursive<…>` parses everywhere, no stub check (`TypeNodeResolver::resolveRecursiveTypeNode()`); new `__recursion<N>` refers to an outer binder | — | `ClassNameScope::KEYWORDS` lacks `__recursive`/`__recursion` | — | nette: add the keywords |
| Anonymous recursive types describe as `__recursive<…>` at precise and cache level, and as `*RECURSION*` only at typeOnly and value. A named alias describes as its body with the alias name at the reference at every level except cache (`Name#id`). `toPhpDocNode()` always gives `__recursive<…>` with `__recursion`/`__recursion<N>` | — | Anonymous types now survive `ScopeValueTyper`'s round trip; a named alias still degrades to `mixed` | Settles on the anonymous form through the `toPhpDocNode()` candidate | nette may adopt the `toPhpDocNode()` fallback |
| `RecursiveType` keeps per-process static assumption stacks (comparisons) | None of ours | — | — | Nothing to do: PHPStan's own state |
| **Bleeding-edge hang** in `OverlappingArrayUnionRule::areToldApart()`: unbounded recursion on `__recursive<list<list<__recursion>>>` reassigned in a `while` loop. Found while writing the smoke fixture; plain PHPStan with `bleedingEdge.neon`, an 11-line reproducer, memory exhausted | Our tests and `make phpstan` include bleeding edge; the fixture avoids that loop shape | `make phpstan` includes bleeding edge | Same | Report upstream (owner) |
| **Core hang** in `VarTagTypeRuleHelper::isValidSuperType()` (uncapped): `@phpstan-type R list<list<R>>` with `/** @var R $y */ $y = $r;`, from level 2 with `reportWrongPhpDocTypeInVarTag: true` and the default `reportAnyTypeWideningInVarTag: false`. Found by the phpstan-nette review | — | Its port caps it at 8 | — | Report upstream (owner) |
| Bleeding edge `recursiveLoopTypes`: loops may infer a `RecursiveType` | — | Consumers on bleeding edge feed recursive types into `ScopeValueTyper`, form defaults and `ComponentAdds` | A top-level `while` building a linked list round-trips | Fixtures in the dependents |
| `@api` `SideEffects`, `FunctionReflection::getSideEffects()`, `ExtendedMethodReflection::getSideEffects()` (#7120): named effects, `writes-this`, written and called parameters at declaration level. `@api` `Dynamic{Function,Method,StaticMethod}SideEffectsExtension`; their registry is internal | Refines the `CallEffect` defaults of `ScopeFeed::effect()` for callees the call binds (2026-12-04, [general-semantics.md](general-semantics.md#phpstans-listed-side-effects-as-call-defaults-2026-12-04)) | Could feed the `INVOKING_FUNCTIONS`/`READING_FUNCTIONS` lists, partly | — | Adopted in the core: [side-effects-differential.md](side-effects-differential.md) |
| 352 built-ins and `clamp()` now pure (#7118, #7116) | `hasSideEffects()->no()` gives `CallEffect::pure()` for more built-ins | — | — | No test of ours moved |
| No public way to know PHPStan wrote an argument back at a call. `VariableAssignNode` is byte-identical and still internal; `SideEffects::writesParameter()` says what a declaration may write, not what the walk wrote back | `Facts\WriteBackAdapter` stays (owner-confirmed 2026-12-04) | — | Its doc's "now marked for the Turbo extension" is wrong (the attribute was already in 2.3.7) | — |
| `Node\YieldStatement` (`@api`) and `getYieldStatementsWithScope()` on the return-statements nodes; `MethodReturnStatementsNode::$classMethod` is now a public property | `ScopeFeed` reads only `getClassMethod()` | — | — | Nothing |
| Object aliases tracked on the scope (#7241, internal `ObjectAliasExpr`), remembered `$this` property types across calls that cannot write them (#7119), internal `OffsetWriteBaseExpr` | These are scope-holder keys only; never handed to node callbacks | `ScopeValueTyper` sees more precise property types (the cache salt covers it) | Not referenced | Nothing |
| Nested loops converge per pass (#7171, #7183); `LOOP_SCOPE_ITERATIONS` 3 → 10 | A consumer's walk may visit a loop body more often; feeding is a join | Re-measure the `ScopeValueTyper` pass cost | Marker handlers may run more often (output depends only on the scope) | nette: re-measure |
| PHP-Parser 5.10.0: performance and fixes, no new nodes | Development floor `^5.10.0` | Same | Same | Done here |
| Collected data spooled to a file (#6976); fix diffs of `CollectedDataNode` rules built only with `--fix` (#7310) | — | `LatteFixStrippingRegistry`'s expensive path now runs only with `--fix` | — | — |
| `@phpstan-type` above functions and methods (#7295), generic aliases (#7287) | The smoke fixture uses a function-level alias | — | Not for file headers | — |
| `ResultCacheMetaExtension`: unchanged, still `@deprecated`; `ResultCacheValueExtension`: unchanged | Both meta extensions stay (`class.implementsDeprecatedInterface` ignores) | Same | Same | — |
| `projectType: open|closed` (#7283) | Replaces `orisai.trace.packageType` and the root `composer.json` `type` (`Support\PackageType`, owner 2026-12-04) | Same, through the core | It is not a "closed top level" | Done |
| A top-level maybe-defined variable, `isset($x) \|\| $x = 2;`, includes, `__DIR__`, unknown `@phpstan-` tags, write-back source, PHPDoc-only specified types, main-process hook (spaghetti's nine limitations in `phpstan-upstream.md`) | — | — | **2.4.0 lifts none of them.** New: an include no longer narrows anything (#7161) | Keep them as upstream requests |
| No node after a file's top-level walk (no `ExecutionEndNode` for a file) | `ScopeFeed::completeFile()` added | — | Can use it instead of its own end marker | Upstream request (below) |
| New `Type` methods: `toExactNumberSet`, `getKindMask`, `getStringRefinement`, `tryUnion`, `tryIntersect`; the `getFirst/LastIterable*` deprecations were dropped | No own Type classes | Its types inherit them from `ObjectType`/`ObjectShapeType`; TypeCombinator now decides unions through them | No own Type classes | nette: the forms union fixtures are the check |
| New PHPStan errors on our own code. The analysis is stricter: properties remembered across `$this` calls, conditional types joined | Five reports on 2.3.7-clean code; all fixed | — | — | Fixed in `a710fff` (below) |

## phpstan-trace

The non-`@api` PHPStan symbols used in `src/` are all present in 2.4.0 with unchanged signatures, and none was
deprecated:
- `VariableAssignNode`;
- `BootstrapFilesRunner::mergeNewAutoloadFunctions()`;
- `PathRoutingParser`;
- `CpuCoreCounter`;
- `ExtensionVersionProvider` (only the scoper prefix changed);
- `ParserErrorsException`;
- `CouldNotReadFileException`;
- the service `fileExcluderScan` and `FileExcluder::isExcludedFromAnalysing()` (2026-12-06, the class hierarchy's
  scanned set leaves out what PHPStan excludes from scanning: [class-hierarchy.md](class-hierarchy.md#excludepaths)).

The `@api` classes the core uses changed only by additions: `getSideEffects()`, yields with their scopes, and the new
`Type` methods.

- **Fixed (a710fff).** 2.4.0 reported five errors on code that was clean under 2.3.7. Each was resolved without an
  ignore:
  - `$this->tries[$index]['phase'] = …` (and the continuation appends). 2.4.0 writes offsets weakly and forgets a
    property's offsets across `$this` calls, so it derived a broken element type. These go through two small helpers,
    `enterPhase()` and `addContinuation()`, which write the whole element back.
  - The composer's `array_pop($this->tries)[1]` became a read by index before the pop.
  - Two always-true conditions are now known and were removed: `$catchHandler !== null` inside `if ($finally !== null)`,
    and `$effect ?? …` where `$effect` is set on every path.
- **Recursive types.**
  - An audit of `src/` found no hand-written descent over value or offset types. The type reads are:
    - `ScopeFeed`: `toBoolean()`, `isNull()`, `isIterableAtLeastOnce()`, `isObject()`, `getObjectClassNames()`,
      `getCallableParametersAcceptors()`, `hasMethod()`, `NeverType`;
    - `Debug\TraceRecording`: `getObjectClassNames()`;
    - the composer: `isCallable()`.
    All of these are PHPStan's own methods, and PHPStan's `RecursiveTypeTest` checks they return.
  - The smoke fixture `tests/Unit/Facts/Fixtures/ScopeFeed/recursive.php` runs on every profile, PHP 7.4 included,
    with no skip. It passes a function-level `Json` alias, `__recursive<array<…>>`, a recursive generic object, a
    recursive callable parameter, a class alias with `@param-out` and `filter_var(…, FILTER_REQUIRE_ARRAY)` through:
    - a condition;
    - a foreach;
    - a `do`-`while`;
    - a clone;
    - a callable call;
    - a by-reference out type;
    - a coalesce;
    - the identity facts.
    It asserts the answers.
  - The `while` reassigning `__recursive<list<list<__recursion>>>` is left out: it hangs PHPStan itself under bleeding
    edge (above).
- **Deleted:** nothing. The core had no gate on the 2.3 line. The `method_exists()` around
  `mergeNewAutoloadFunctions()` and the skip in `BootstrapFilesLoaderTest` guard an internal method against removal;
  they are not a version check, and they stay.
- **Kept:** `WriteBackAdapter`. There is still no public write-back fact (owner-confirmed ruling, 2026-12-04).
- **Adopted 2026-12-04:** `getSideEffects()` refines the default `CallEffect`s of `ScopeFeed::effect()` for callees
  the call binds; the rules and what it changed are in [general-semantics.md](general-semantics.md) and
  [side-effects-differential.md](side-effects-differential.md).

## phpstan-nette

From the review of its committed HEAD; its agent raises the floor in parallel.

- **Internal API: nothing to adapt.**
  - `ScopeValueTyper`'s walk is unchanged in 2.4.0. That covers:
    - `processFileNodes(): ?Dependencies`, which already returned that in 2.3.7;
    - `processStmtNodesInternal()`, `suspendNodeGatherers()` and `restoreNodeGatherers()`;
    - `MutatingScope::toWalkScope()` and `push/popExpressionResultStorage()`;
    - `ExpressionResultStorage`, `ScopeFactory` and `ScopeContext`;
    - `StatementContext::createTopLevel()`, which gained loop-head state but has the same API;
    - `DependencyResolver::resolveFileDependencies()` and `ValueDependencyCollector`'s private properties.
  - Also unchanged: `TypeStringResolver`, `VarTagTypeRuleHelper`, the parser seam, `FileExcluder` (internals only),
    `TypeSpecifier::create()` and `SpecifiedTypes`.
  - `FileTypeMapper`'s variable key changed (`v8-` became `v11-<ver>-<rootDir>`). `SimplifiedAstNameScopeCache` only
    appends to it, so it keeps working.
- **Must adapt:**
  - `LatteEdgeScopeCollector::describeCapped()` lacks `readsBack`, so a named recursive alias (`list<Item>`) still
    reaches narrowing slices.
  - `ClassNameScope::KEYWORDS` needs `__recursive` and `__recursion`.
  - `TypeCanonicalizer.php:84-88` compares with `'PHPStan\Type\Generic\BenevolentUnionType'`, which does not exist. The
    branch never fires; use `instanceof BenevolentUnionType`. This bug predates 2.4.
  - Comments that say "verified against 2.3.6" or "2.3" need updating.
  - Re-measure the `ScopeValueTyper` pass cost now that loops iterate up to 10 times.
- **Can adopt:**
  - the `toPhpDocNode()` fallback for named aliases in `ScopeValueTyper::describe()`, then bump `FORMAT_VERSION`;
  - `getSideEffects()` for the attachment trace's function lists, in part.
- **Can delete:** nothing. Every workaround's upstream cause is still in 2.4.0:
  - `ResultCacheMetaExtension` (deprecated);
  - `bootstrapFiles` order;
  - `RerunValueExtension`;
  - `IssetabilityDescriptor`;
  - `resolveScopeStateType()`;
  - `PropertyAssignNode`.
- **From this core's changes:** see "Changed public signatures" in the B items below and in public-api.md.
  `ScopeWalk::walk()` now returns the walk's dependencies. That is what `processFileNodes()` gives, so it is ready for
  moving `ScopeValueTyper`.

## phpstan-spaghetti

From the review of its committed HEAD; it already requires `^2.4.0` (7c86ee6) and removed its `RecursiveType` skip.

- **The nine limitations of `phpstan-upstream.md`: none is lifted.** The relevant 2.4.0 code is byte-identical to
  2.3.7:
  - `canAnyVariableExist()`, `getVariableType()`;
  - the boolean handlers;
  - `IncludeHandler`'s invalidation;
  - `usePathConstantsAsConstantString`;
  - `POSSIBLE_PHPSTAN_TAGS`;
  - `ArgumentsHandler`'s write-back;
  - the `SpecifiedTypes` methods;
  - the deprecated `ResultCacheMetaExtension`.

  New in 2.4.0: an include no longer narrows anything (#7161).
- **Internal API:** every internal symbol it uses is unchanged:
  - the statement handlers;
  - `InternalStatementResult`;
  - `ExpressionResultStorage`;
  - `MutatingScope::assignVariable`/`getVariableType`/`canAnyVariableExist`/`applySpecifiedTypes`;
  - `mergeWith` (it gained an optional parameter);
  - `TypeSpecifier::create`;
  - `processFileNodes`/`processStmtNodes`/`suspendNodeGatherers`;
  - `DependencyResolver`;
  - `FileFinder` and the parser services;
  - `UnreachableStatementRule`;
  - `VariableAssignNode`.
- **Recursive types:** `TypeDescriptions` is stable on round trips:
  - a global `Json` alias settles on its anonymous `__recursive<…>` form;
  - a shape holding it, nested binders and `__recursion<2>` all read back as supertypes;
  - a detached `__recursion#id` falls back to `mixed`;
  - the study's "anonymous types become mixed" and "grows per hop" no longer hold.

  The comment at `TypeDescriptions.php:63-65` holds only for named aliases.
- **Must:** doc corrections only. Drop "now marked for the Turbo extension" from `phpstan-upstream.md` §6, and update
  `phpstan-hook-proposal.md`'s "as of 2.3.7" label.
- **Can adopt:**
  - `ScopeFeed::completeFile()` instead of its own top-level completion (B3 below);
  - a bleeding-edge fixture of a script loop that builds a linked list exported through an include.
- **Can delete:** nothing more. The PHP 7.4 OPcache worker workaround stays.

## Upstream requests (for the owner to file)

The issue texts, each reproduced on the released 2.4.0 phar in an empty project, are in
[upstream-reports/](upstream-reports/):

1. Unbounded recursion in `OverlappingArrayUnionRule::areToldApart()` on a recursive type under bleeding edge, level 0:
   [overlapping-array-union-rule-recursion.md](upstream-reports/overlapping-array-union-rule-recursion.md).
   ```php
   /** @param __recursive<list<list<__recursion>>> $deep */
   function f(array $deep): void { while ($deep !== []) { $deep = $deep[0][0] ?? []; } }
   ```
2. Unbounded recursion in `VarTagTypeRuleHelper::isValidSuperType()` with `@phpstan-type R list<list<R>>`, level 2,
   `reportWrongPhpDocTypeInVarTag: true` and the default `reportAnyTypeWideningInVarTag: false`, no bleeding edge:
   [var-tag-type-rule-helper-recursion.md](upstream-reports/var-tag-type-rule-helper-recursion.md).
3. A node after a file's top-level walk (an `ExecutionEndNode` for the file, or a node carrying the final scope).
   Function-likes have one; files do not:
   [file-end-node-request.md](upstream-reports/file-end-node-request.md).
4. Still open from before: a public write-back fact (which by-reference arguments the walk wrote back), and the nine
   limitations in phpstan-spaghetti's `phpstan-upstream.md`.
