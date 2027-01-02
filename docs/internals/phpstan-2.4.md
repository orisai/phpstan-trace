Maintainer documentation; the user-facing guide is ../../README.md.

# PHPStan 2.4

What PHPStan 2.4 changes for the core, the rules that follow from it, and what to check on a new PHPStan version.

## The floor

The core requires `phpstan/phpstan ~2.4.0` (and `nikic/php-parser ~5.10.0` for development). Recursive types exist
since 2.4.0 and have to be handled anyway, and the `lowest` profiles then test the release the code is written
against. A new PHPStan feature is used by raising the floor, not by a runtime version check. The constraint allows the
checked minor only: its patch releases install, a new minor does not until the symbols below were checked against it
and the constraint names it (`~2.4.0 || ~2.5.0`). The releases checked are in [supported-versions.md](supported-versions.md).

## Internal PHPStan symbols the core uses

These are not `@api`; on a new PHPStan version check each still exists with the same signature:

- `VariableAssignNode` (`Facts\WriteBackAdapter`);
- in `Facts\NodeScopeWalk`: `NodeScopeResolver::processFileNodes()`, `processStmtNodesInternal()`,
  `suspendNodeGatherers()` and `restoreNodeGatherers()`, the properties `returnStoredExpressionResults` and
  `consumeStoredExpression`; `MutatingScope::toWalkScope()`, `enterTrait()`,
  `pushExpressionResultStorage()` and `popExpressionResultStorage()`; `ExpressionResultStorage`;
  `DependencyResolver::resolveFileDependencies()` and its `ResolvedDependencies` (`getClassReflections()`,
  `getFileDependencies()`, `getUsedTraitFileDependencies()`);
- in `Support\RecordedDependencies`: `DependencyResolver::resolveFileDependencies()` and its `ResolvedDependencies`
  (`getFileDependencies()`, `getUsedTraitFileDependencies()`, `getPackageDependencies()`, `getClassReflections()`), and
  `createFoundSymbolDependencies()`;
- in `Support\AbsentSymbols`, `Support\NamedSymbols` and `Support\SymbolLookups`: `createKey()` of
  `ClassResultCacheValueExtension`, `ConstantResultCacheValueExtension` and `FunctionResultCacheValueExtension`, and
  `getParentClassName()`, `getInterfaceClassNames()` and `getTraitClassNames()` of BetterReflection's `ReflectionClass`;
- in `Support\AbsentDeclarationsRule`: `ValueDependencyCollector::enterDeclaration()`, `recordMissingSymbol()` and
  `leaveDeclaration()`;
- in `Support\ExtensionReads`: `ValueDependencyCollector`, its private properties `collectedDataRuleValues` and
  `classDeclarations` and its private static `$context`, and the value extensions `ClassResultCacheValueExtension`,
  `ConstantResultCacheValueExtension`, `FunctionResultCacheValueExtension` and `FileResultCacheValueExtension`;
- in `Support\UnrecordedFinds`: `ValueDependencyCollector`, its private properties `analysisFoundSymbols` and
  `collectedDataRuleValues`, where the value of a symbol found is null until asked for, and its private static `$context`;
- `Cache` (`Support\FileNames`, `Support\ClassAncestors`);
- `ExportedNodeFetcher` (`DeclarationDigestTest` only);
- `NeonAdapter` (`Support\InferenceInputs`);
- `BootstrapFilesRunner::mergeNewAutoloadFunctions()`;
- `PathRoutingParser`; its service `pathRoutingParser` with the argument `currentPhpVersionRichParser`, and the services
  `cachedRichParser` and `currentPhpVersionRichParser` (`extension.neon`);
- `CpuCoreCounter::getNumberOfCpuCores()`, which applies `parallel.loadLimit`, and the private constant `AUTO_PROCESSES_LIMIT` of `Parallel\Scheduler`, its cap of
  `maximumNumberOfProcesses: auto` (20 in 2.4.0, 28 from 2.4.1), read by `Support\BuildProcesses`;
- the private constant `DEFAULT_TIMEOUT` of `Parallel\ParallelAnalyser`, the least `parallel.processTimeout` (600
  seconds), read by `Support\ProcessTimeout`;
- the tag names in the loops of `PhpDocNodeResolver` and the priority of templates in `FileTypeMapper`
  (`Support\PhpDocTags`, [phpdoc-tags.md](phpdoc-tags.md));
- `ExtensionVersionProvider`;
- `ParserErrorsException`;
- `CouldNotReadFileException`;
- the service `fileExcluderScan` and `FileExcluder::isExcludedFromAnalysing()` (`ScannedFiles::walk()`, see
  [class-hierarchy.md](class-hierarchy.md#excludepaths)).

The `method_exists()` around `mergeNewAutoloadFunctions()` and the skip in `BootstrapFilesLoaderTest` guard an internal
method against removal; they are not a version check.

## Recursive types

PHPStan 2.4 has recursive type aliases (`@phpstan-type Json null|bool|int|float|string|array<Json>`) and anonymous
recursive types (`__recursive<array<string, string|__recursion>>`, `__recursion<N>` for an outer binder), represented by
`PHPStan\Type\RecursiveType` (not `@api` but `RecursiveType::create()`).

- The structural methods (`describe()`, `equals()`, `traverse()`, `toPhpDocNode()`, `getReferencedClasses()`) stop at
  the reference, so `TypeTraverser::map()` terminates.
- The value methods (`getIterableValueType()`, `getOffsetValueType()`, `getArrays()`, …) answer from the body unfolded
  once, so `getIterableValueType()` of `Json` contains `Json` again. A hand-written descent over value or offset types
  never ends without a visited set compared with `equals()` or a depth cap.
- Rule: `src/` has no hand-written descent over types; every type read is a PHPStan method (`toBoolean()`, `isNull()`,
  `isIterableAtLeastOnce()`, `isObject()`, `getObjectClassNames()`, `getCallableParametersAcceptors()`, `hasMethod()`,
  `isCallable()`), which PHPStan's `RecursiveTypeTest` checks return. A new descent needs a guard.
- A precise `describe()` is not an identity and does not read back (an alias name, or `*RECURSION*` at `typeOnly` and
  `value`); only `cache()` is unique. `toPhpDocNode()` gives a `__recursive<…>` that reads back.
- A recursive type is a cyclic object graph: `serialize()` handles it, `var_export()` and `json_encode()` do not. The
  core's stores hold strings and arrays only, unserialised with `allowed_classes=false`, never `Type` objects.
- The core parses no PHPDoc and has no `Type` classes of its own.
- The smoke fixture `tests/Unit/Facts/Fixtures/ScopeFeed/recursive.php`
  (`ScopeFeedTest::testRecursiveTypesPassThroughEveryTypeReadingPoint`) runs on every profile and passes a
  function-level alias, `__recursive<array<…>>`, a recursive generic object, a recursive callable parameter, a class
  alias with `@param-out` and `filter_var(…, FILTER_REQUIRE_ARRAY)` through a condition, a foreach, a `do`-`while`, a
  clone, a callable call, a by-reference out type, a coalesce and the identity facts. It leaves out a `while`
  reassigning `__recursive<list<list<__recursion>>>`, which hangs PHPStan 2.4.0 under bleeding edge
  ([report](upstream-reports/overlapping-array-union-rule-recursion.md), fixed in 2.4.1).
- Cycles of the trace (open questions, `Composer::withinBudget()`, recursion cuts) and include cycles are about
  reachability, not values; recursive types do not apply to them.

## What else 2.4 changes for the core

- **Listed side effects** (`SideEffects`, `FunctionReflection::getSideEffects()`,
  `ExtendedMethodReflection::getSideEffects()`, `@api`): they refine the `CallEffect` defaults of `ScopeFeed::effect()`
  for a callee the call binds ([semantics.md](semantics.md)). 352 more built-ins are pure, so `hasSideEffects()->no()`
  gives `CallEffect::pure()` for them.
- **No public write-back fact.** `VariableAssignNode` is still internal and `SideEffects::writesParameter()` says what
  a declaration may write, not what the walk wrote back, so `Facts\WriteBackAdapter` stays.
- **Return statements.** `MethodReturnStatementsNode::$classMethod` is a public property; `ScopeFeed` reads only
  `getClassMethod()`.
- **Object aliases on the scope** (internal `ObjectAliasExpr`, `OffsetWriteBaseExpr`) are scope-holder keys, never
  handed to node callbacks; nothing reads them.
- **Loops converge per pass** (`LOOP_SCOPE_ITERATIONS` 10): a consumer's walk may visit a loop body more often. Feeding
  the scope tier is a join, so the answers do not change.
- **`projectType: open|closed`** is the project type the core reads ([architecture.md](architecture.md)).
- **No node after a file's top-level walk**: a consumer completes the file with `ScopeFeed::completeFile()`
  ([request](upstream-reports/file-end-node-request.md)).
- **`ResultCacheMetaExtension`** is still `@deprecated` and `ResultCacheValueExtension` unchanged; the core implements
  both (the meta extensions with `class.implementsDeprecatedInterface` ignored).
- **Stricter analysis of the core's own code.** PHPStan 2.4 writes offsets weakly and forgets a property's offsets
  across `$this` calls, so a nested offset write into a property derives a broken element type. `VariableEffectsBuilder`
  therefore writes a try's state through `enterPhase()` and `addContinuation()`, which write the whole element back.

## Upstream requests

The issue texts, each reproduced on the released 2.4.0 phar in an empty project, are in
[upstream-reports/](upstream-reports/):

1. Unbounded recursion in `VarTagTypeRuleHelper::isValidSuperType()` with `@phpstan-type R list<list<R>>`, level 2,
   `reportWrongPhpDocTypeInVarTag: true`, no bleeding edge (2.4.1 still exhausts the memory):
   [var-tag-type-rule-helper-recursion.md](upstream-reports/var-tag-type-rule-helper-recursion.md).
2. A node after a file's top-level walk (an `ExecutionEndNode` for the file, or a node carrying the final scope):
   [file-end-node-request.md](upstream-reports/file-end-node-request.md).
3. A public write-back fact: which by-reference arguments the walk wrote back, and whether the callee promised it.
   No draft yet.
4. The scopes and types of a body PHPStan is analysing, for an extension following the same body:
   [reuse-body-walk-request.md](upstream-reports/reuse-body-walk-request.md).

The unbounded recursion in `OverlappingArrayUnionRule::areToldApart()`
([overlapping-array-union-rule-recursion.md](upstream-reports/overlapping-array-union-rule-recursion.md)) is fixed in
2.4.1 and needs no report.
