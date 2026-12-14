Maintainer documentation; the user-facing guide is ../../README.md.

# Public API

The types the extensions built on the core may use, as listed when the core was extracted (2026-11-29). The
extensions pin it: phpstan-nette's `tests/Architecture/TracingApiTest.php` lists them.


The API is pinned by `tests/Architecture/TracingApiTest.php` (step 3, 2026-11-29): no class outside
`OriPhpstan\Trace` may depend on a core class it does not list. The list is every core class without
`@internal` (54 types). A new core class is internal for the domains until it is added there, so a widening is always a
deliberate edit of that file.

Additions to the study's list, each deliberate:
- `CallableTarget`: the `HandlerArguments` contract hands it (`HandlerArguments::of(CallableTarget $handler, …)`),
  and `Forms\Tracing\FiredHandlerArguments` implements it. The study had it internal.
- `HandlerArguments`, `TraceRecorder`: contracts added since the study.
- `Includes\IncludeResolver`, `IncludeSite`, `IncludeAnswer`, `IncludeReach`: the include contract (planned in the
  study, now built); `Component\Tracing\AttachmentTraceHooks` and phpstan-spaghetti's seam use them.
- `Debug\TraceLabeller`: the dump's label contract, implemented by `ComponentTreeTraceLabeller` and
  `FormsTraceLabeller`.
- `Model\BodyModelRegistry`: kept public (the study wanted it replaced); `Component\Tracing\ModelledMembers` asks it
  which members are modelled, which is the registry's purpose.
- `Model\FileBodyModels`, `Model\ModelVocabulary`, `Parse\*`, `VendorBoundary`: services and user-facing names.
- the whole of `Support` but its three helpers: `OpenQuestions`, `QuestionMemo`, `ForkedRunner` and the moved support.
- `Support\SpawnedRunner`, `Support\SpawnedJob` (2026-12-13): `ForkedRunner`'s sibling where the process cannot fork,
  subprocesses booting the configuration that run a job service of the dependent's (phpstan-nette's
  `PreAnalysisFactsJob`). `SpawnedJobs`, their entry point, `SpawnedContainer`, the main process's container a
  subprocess builds again, and `BuildProcesses`, the process count both runners share, are internal.

Added for the dependents' steps 2 and 3 of the general semantics migration ([general-semantics.md](general-semantics.md#5-migration-order),
2026-11-30), not consumed by a dependent yet: the variable effects query, `Facts\{VariableEffects, VariableEffect,
Point, Reason, Tier}` (`VariableEffects::of($body)`: the effects per point, on a name, of statements, the nested
closures' effects). phpstan-spaghetti's write and read sets (step 2) and phpstan-nette's `ReadPoint` (step 3) are to
read them instead of walking the syntax. A dependent's `TracingApiTest` lists them when it starts to.

Added for the dependents' consumer rewrites (phpstan-spaghetti's leftover cases, phpstan-nette's `ReadPoint`, step 3 of
the migration, [general-semantics.md](general-semantics.md#step-2s-requests-and-step-3-landed-2026-11-30), 2026-11-30),
not consumed by a dependent yet: `Facts\{Place, PlaceStep}` (what an effect acts on, `VariableEffect::getPlace()`),
`Facts\Declaration` (the function-likes a body declares, `VariableEffects::declarations()`, computed on demand), and the
control flow `Facts\{ControlFlow, ReachingWrites, ReachingWrite, StoppingPoint}` (`VariableEffects::flow()`:
`reachingWrites()`, `reachingWritesBefore()`, `reaches()`, `ranBefore()`, `changedBetween()`, `stoppingPoints()`).
`VariableEffects::of()` takes the analysed PHP version (`PHP_VERSION_ID` format) as an optional second argument;
`annotations()` and `globals()` list the doc tags naming a variable and the effects on global variables.

Added for the first consumer's requests ([general-semantics.md](general-semantics.md#the-first-consumers-requests-landed-2026-11-30),
2026-11-30): `Facts\Call` (`VariableEffects::calls()`: the call sites of a body with their names, function candidates
and arguments) and `Facts\Assumptions` (what a consumer knows a call or include writes, given to `reachingWrites()`,
`reachingWritesBefore()` and `changedBetween()`); `VariableEffects::of()` takes a property hook.

Added for step 4, the scope tier ([general-semantics.md](general-semantics.md#step-4-the-core-side-the-scope-tier-2026-11-30),
2026-11-30): `Facts\{ScopeFacts, ScopeFeed, CallScope, ArgumentScope}` (`VariableEffects::scope()`: what a consumer's
PHPStan walk feeds per call and condition, and the scope-tier effects and flow), service `orisai.trace.scopeFeed`:
autowired, so a dependent injects the one feed by name as it does the other core services (`feed:
@orisai.trace.scopeFeed`, like `questions: @orisai.trace.openQuestions`) or by a constructor parameter typed `ScopeFeed`
of an autowired service, instead of constructing its own (a test without the container may still construct it: its
constructor takes the reflection provider and PHPStan's container).
Internal methods of public classes: `VariableEffect::withScope()`, `VariableEffects::argumentEffects()`,
`VariableEffects::scopedFlow()`.

Added for step 5 and the first consumer's requests ([general-semantics.md](general-semantics.md#step-5-the-core-side-phpstan-decides-what-the-syntax-cannot-2026-11-30),
2026-11-30): `ControlFlow::reachingWritesAtExit()`, `reachingWritesAtStop()`, `runs()`; `ArgumentScope::getPassing()`,
`isByReference()`, `getOutTypeSource()`, `isWrittenBack()` and their constants; `ScopeFacts::knowsLoop()`,
`feedLoop()`, `loopAt()`, `feedWriteBack()`, `complete()`, `isComplete()`, `flow(bool $phpDocTypesAsCertain)`,
`conditionAt(…, bool $phpDocTypesAsCertain)`, `feedCondition(Expr, ?bool, bool $native)`. The service
`orisai.trace.scopeFeed` is autowired. Internal methods of public classes: `VariableEffects::conditionOf()`,
`decidesLoop()`, `CallScope::withWrittenBack()`, `ArgumentScope::withWrittenBack()`, `StoppingPoint::getPositions()`;
internal class `Facts\WriteBackAdapter` (the one reader of PHPStan's `VariableAssignNode`).

Added for step 6, object identity, and the consumers' requests ([general-semantics.md](general-semantics.md#step-6-the-core-side-object-identity-2026-11-30),
2026-11-30): `Facts\{Structure, StatementPosition}` (`VariableEffects::structure()`: the statement lists holding a node,
earlier siblings, the loop, try and closure around), `Declaration::IN_*` and `getConstantExpression()` (closures of
constant expressions), the identity facts `Facts\{ObjectFacts, LocalObject, ObjectEvent, HeldObjects, ObjectChange}`
(`VariableEffects::objects()`, `ScopeFacts::objects()`), what a domain says a call does `Facts\{CallEffect,
CallEffects, CallPayload}` (`Assumptions::withCall()`, `withCallEffects()`, `callEffectAt()`, `calls()`), the scope
tier's defaults `CallScope::getEffect()`, `ScopeFacts::feedClone()`, `cloneAt()`, and the scope pass
`Facts\{ScopePass, ScopeWalk}` (service `orisai.trace.scopePass`, autowired). Internal: `Facts\ObjectFlow`;
internal methods of public classes: `ControlFlow::passes()`, `graph()`, `positionsBefore()`, `aliasesOf()`,
`positionsOfEffect()`, `ObjectEvent::getPositions()`, `ObjectFacts::__construct()`.

Internal (`@internal`): `Facts\{VariableEffectsBuilder, Selection, ObjectFlow}`, `Ir\{Arm, Branch, Jump, Loop, MagicCall, Node, PropertyAccess, TryNode}`,
`Summary\{SummaryBuilder, ScopeAccess}`, `Compose\{CallableComposition, ArrayLocals}`,
`Debug\{TraceDump, TraceDumpRule, TraceHistory, TraceRecording, ShortNamePrinter}`,
`Includes\{IncludeResolvers, IncludeResolversMetaExtension}`, `Model\BodyModelsMetaExtension`,
`Support\{ClassLikeDeclarations, SourceTokenDigest, RuntimeOnlySymbols}`. PHPStan's own internal-usage rules report a
use from another root namespace only, so within `OriPhpstan\` the tag is documentation and the phpat rule is the
enforcement; the core's unit tests (root namespace `Tests`) may read internals (`tools/phpstan.common.neon`), and so may
a dependent's tests through an ignore of their own ([design-rulings.md](https://github.com/orisai/phpstan-nette/blob/v1.x/docs/internals/design-rulings.md#the-tracing-cores-public-api-2026-11-29)).

Baselined reaches (in `tools/phpstan.common.neon`, with counts), left because removing them changes code other branches
edited ([follow-ups.md](https://github.com/orisai/phpstan-nette/blob/v1.x/docs/internals/follow-ups.md#architecture)):
- `NetteTracing\ComponentTree\ComponentTreeTraceHooks` → `ArrayLocals::literal()`, `targets()`, `isKept()` (3);
- `Component\Tracing\StatementMentions` → `ScopeAccess::of()` and its constants (4).

The rule was proven to bite: a probe class in `Forms` taking `SummaryBuilder` and `ClassLikeDeclarations` was reported
by `testTheAreasUseOnlyTheTracingCoresPublicApi`, its `MethodSummaries` parameter was not. The code merged on `v1.x`
since the branch's base (template properties, the perf round, the event senders) reaches no further: no addition to the
list was needed.

A public API that exposes `PathState`'s string ids is a real commitment, because every domain encodes them. The
alternative, a facade over ids, is a rewrite of every domain file. **I recommend committing to the ids as they are and
documenting the `@` prefix as the core's namespace.** Section 3 then adds a domain prefix.


Changed 2026-12-04 (the owner-confirmed defaults): `ScopeFacts::flow(?bool)`, `objects(?Assumptions, ?bool)`,
`conditionAt(Expr, ?bool)`, `loopAt(Node, ?bool)` take null (the default) for the project's `treatPhpDocTypesAsCertain`
as the feed was configured; `ScopeFeed::__construct(ReflectionProvider, Container, bool $treatPhpDocTypesAsCertain =
false)`; added `ScopeFacts::treatsPhpDocTypesAsCertain()`; internal `ScopeFacts::followPhpDocTypes()`.

Added 2026-12-04 (a terminating operation ends the path, [general-semantics.md](general-semantics.md#a-terminating-operation-ends-the-path-2026-12-04)):
`Compose\TerminatingOperations`, `CallEffect::getThrows()`, `StoppingPoint::getThrown()`; signatures, compatible:
`CallEffect::terminating(?string $throws = null)`, `VariableEffects::flow(?Assumptions $assumptions = null)`,
`ScopeFacts::flow(?bool, ?Assumptions $assumptions = null)`, `StoppingPoint::__construct(…, array $positions = [],
?string $thrown = null)`, `ControlFlow::__construct(…, array $scope = [], array $terminations = [])` (internal);
internal `VariableEffects::terminations()`, `scopedFlow(…, array $terminations = [])`. Behaviour: a clone is a position
of the flow (`ControlFlow::graph()`'s operations list it).

Changed 2026-12-04 (the scope pass checklist, [general-semantics.md](general-semantics.md#step-6-the-core-side-object-identity-2026-11-30)):
`ScopeWalk::walk(callable): ?array` (was `bool`: the files the walk depended on, null when incomplete),
`ScopePass::run(VariableEffects, ScopeWalk, ?string $context = null): ?array` (was `bool`: the dependencies, null when
nothing was completed), added `ScopePass::fed()`, `VariableEffects::sameBody()`, `ScopeFacts::completedContexts()`,
`dependencies()`; compatible: `ScopeFacts::complete(?string $context = null)`, `isComplete(?string $context = null)`;
internal `ScopeFacts::dependOn()`. Behaviour: `VariableEffects::of()` of a shallow clone of a method sharing its
statements returns the facts built first (a trait method in each using class); `ScopeFeed` ends a trait method at the
clone's return statements node and completes the using class's context.

Added 2026-12-04: `ScopeFeed::completeFile(array $stmts, VariableEffects $facts): bool` (a file's top level completed by
its consumer, [general-semantics.md](general-semantics.md#a-files-top-level-completed-by-its-consumer-2026-12-04)).

Changed 2026-12-05 (an exit is never caught, [general-semantics.md](general-semantics.md#an-exit-is-never-caught-2026-12-05)):
added `CallEffect::exiting()`, `exits()`; behaviour: `terminating()` without a class gives its stopping point
`getCaught()` POSSIBLE under `catch (Throwable)` (was CERTAIN), `CallEffect::key()` of an exiting effect is `tx`;
internal: `VariableEffects::terminations()` and the `ControlFlow` constructor's `$terminations` entries are
`[operation, kind, caught, class, continuations]`, `ControlFlow::graph()` lists `endTargets` and `throwsAtStart`.

Added 2026-12-05 (the catches a termination reaches, [general-semantics.md](general-semantics.md#the-catches-a-termination-reaches-by-class-2026-12-05)):
`Facts\CatchResolver`, `Facts\PhpstanCatchResolver`, `CallEffect::throwing(?array $classes = null, bool $orExit =
false)`, `getThrownClasses()`, `mayExit()`, `decidesCatches()`, `Assumptions::withCatches()`, `catchResolver()`;
behaviour: `Assumptions::isEmpty()` is false with a resolver only, `getThrows()` is null for several classes or an
exit, `TerminatingOperations::throwsAt()` may answer `A|B`; internal: `ScopeFacts::resolveCatchesWith()`,
`VariableEffects::terminations(Assumptions, ?CatchResolver $catches = null)` with a sixth entry (the edges from a
finally's end), the flow data's `tryRegions` and `operationTries`.

Added 2026-12-05 (the scope pass for a body PHPStan is not analysing, [general-semantics.md](general-semantics.md#the-scope-pass-moved-for-the-template-value-typer-2026-12-05)):
`Facts\ScopeWalks` (service `orisai.trace.scopeWalks`, autowired: `ofBody(string $file, ClassMethod|Function_ $body,
?ClassLike $classLike = null, ?string $usingClass = null)`, `ofFile(string $file, array $stmts)`), `Facts\NodeScopeWalk`
(a `ScopeWalk`; `dependedOnClasses()`; its constructor internal), `ScopePass::stage(VariableEffects, ScopeWalk, ?string
$context = null, ?callable $observe = null): ?ScopeStage`, `Facts\ScopeStage` (`dependencies()`, `keep()`; its
constructor internal). Signatures, compatible: `ScopeFeed::feed(Node, Scope, VariableEffects, ?ScopeFacts $into =
null)` (`$into` internal). Internal: `ScopeFacts::adopt()`. Behaviour: `ScopePass::run()` is `stage()` then `keep()`
(answers unchanged).

Changed 2026-12-06 (a thrown class is exact unless stated with its subclasses, [general-semantics.md](general-semantics.md#a-thrown-class-is-exact-unless-stated-with-its-subclasses-2026-12-06)):
added `Facts\ThrownClass` (`exactly()`, `orSubclass()`, `of()`, `getName()`, `isExact()`, `withoutExactness()`,
`key()`); `CallEffect::throwing(?array $classes = null, bool $orExit = false)` takes names (exact) and `ThrownClass`es,
`getThrownClasses()` returns `list<ThrownClass>|null`; `CatchResolver::catches(ThrownClass $thrown, string $caught)`
(was `string $thrown`); `Compose\TerminatingOperations::throwsAt(): ?array` (a non-empty list of names and
`ThrownClass`es; was `?string`, `A|B`). Behaviour: `PhpstanCatchResolver` answers NEVER for an exact class that is not
the caught class or below it (was POSSIBLE when the caught class is below it); the composer decides its catches with
`PhpstanCatchResolver`.

Changed 2026-12-06 (a call that never returns exits or throws any class, [general-semantics.md](general-semantics.md#a-call-that-never-returns-exits-or-throws-any-class-2026-12-06)):
internal `ControlFlow::__construct($node, $effects, $flow, array $scope = [], array $terminations = [])` and
`VariableEffects::scopedFlow($effects, array $scope = [], array $terminations = [])` (no list of never calls: they are
terminations, internal `VariableEffects::neverReturning()`). Behaviour: a never call's stopping point is caught
POSSIBLE inside a try with a catch (was NEVER); the composer's paths after a call declared `never` (or terminating by a
hook) leave by `exit` and `throw` (was `throw` only). Only a position that may throw leads into a try's catches (same
date): no signature changes.

Added 2026-12-06 (the class hierarchy of a closed project, [class-hierarchy.md](class-hierarchy.md)):
`Hierarchy\Finality` (service `orisai.trace.finality`, autowired: `ofClass(ClassReflection $class, ?string
$consumerFile = null, ?Scope $scope = null)`, `ofMethod(ClassReflection $receiver, string $method, ?string $consumerFile
= null, ?Scope $scope = null)`, `dependency(ClassReflection $class, ?string $consumerFile)`, `countsTestDoubles()`), `Hierarchy\FinalityAnswer` (`getKind()`,
`getReason()`, `isFinal()`, `isWidened()`, `getTip()` and the constants of the kinds and reasons),
`Hierarchy\ClassHierarchy` (`answer()`, `traitMethods()`, `stats()`; `prepare()` is the meta extension's),
`Hierarchy\HierarchyAnswer` (the subclasses, doubles and overriders of one class; its constructor internal),
`Hierarchy\ClassHierarchyValueExtension` (the value extension a dependent's persisted store records as a dependency).
Internal: `DeclarationScanner`, `ScannedFiles`, `HierarchyFactsStore`, `ClassHierarchyMetaExtension`. Signatures,
compatible: `ScopeFeed::__construct(…, ?Finality $finality = null)`; `TraceConfiguration::countTestDoubles()` (the option `countTestDoubles`, default `true`, a regular option since 2026-12-06);
`TestCode::paths()`. Behaviour: in a `closed` project the scope tier binds a method's listed side effects when no
scanned subclass overrides it (reason `sideEffectsClosedProject`), and `new static` / `static::m()` read as the
lexical class when no subclass overrides; in an `open` project nothing changes.
Same date, later: the scanned set leaves out the files PHPStan excludes from scanning (`excludePaths` `analyseAndScan`
or the flat list, [class-hierarchy.md](class-hierarchy.md#excludepaths)); the internal `ScannedFiles::__construct()` and
`ScannedFiles::create()` take PHPStan's scan excluder (the service `fileExcluderScan`). No other signature changes.

Changed 2026-12-06 (the composer enters a catch from the positions of its try, [general-semantics.md](general-semantics.md#the-composer-enters-a-catch-from-the-positions-of-its-try-2026-12-06)):
added `Ir\Leaf::mayThrow()`; internal `VariableEffectsBuilder::cannotThrow()` is public. Behaviour: a catch is entered
from the paths before and after each position of its try that may throw (was the paths entering the try, and for a
`ConvergingState` the paths after each statement and call), a catch of `Throwable` taking them all; a `finally` runs on
those paths too; `ConvergingState` no longer changes how a catch is entered; a path running on from every way out of
an arm or a `finally` carries no thrown class.

Added 2026-12-06 (the outcome a branch is entered on, [general-semantics.md](general-semantics.md#the-outcome-a-branch-is-entered-on-2026-12-06)):
`Compose\ConditionOutcomes` (`assume(Expr $condition, bool $outcome, Frame $frame, PathState $state): ?PathState`,
optional on a domain's `TraceHooks`, as `TerminatingOperations` is), `Ir\Leaf::getAsserted()`; internal
`Compose\AssumedOutcomes` (the core's split, `MAX_SPLIT`), `Ir\Arm::getAssumed()` and the constructor's fifth
parameter, `Ir\Loop::getCondition()` and the constructor's seventh. Behaviour: hooks not implementing the interface see no change. A
dependent's `TracingApiTest` lists `ConditionOutcomes` when it implements it. phpstan-nette's intended use for the clone
guards is written in the section linked above.

Changed 2026-12-07 (abstract classes and interfaces in a closed project, [class-hierarchy.md](class-hierarchy.md#the-decision-hierarchyfinality)):
added `Finality::ofConstant(ClassReflection $class, string $constant, ?string $consumerFile = null, ?Scope $scope =
null)`, `HierarchyAnswer::getRedeclarers()`, `ClassHierarchy::traitMembers()` (was `traitMethods()`: the methods,
the unknown traits and the constants); `FinalityAnswer::__construct(…, ?string $constant = null, bool $interface =
false)`; a subclass entry carries `kind`, `abstract` and `constants`. Behaviour: an abstract class is answered from
its subclasses and an interface from its implementations (were `NOT_A_CLASS`), a trait stays `NOT_A_CLASS` and
`dependency()` answers null for it; the scope tier binds a method of an abstract class no subclass overrides; the
hierarchy facts store's format is 2.

Added 2026-12-07 (what the dependents read of the hierarchy, [class-hierarchy.md](class-hierarchy.md#what-the-dependents-read-2026-12-07)):
`Finality::hierarchyOf()`, `writersOf()`, `accessorsOf()` (2026-12-11), `Finality::WRITES`, `dependency(…, bool
$writes = false)`; `HierarchyAnswer::getDeclaration()`, `getConcreteSubclasses()`, `getConstructorSkippers()`,
`getConstructorSkippingDoubles()`, `getWriters()`, `getAccessors()` (2026-12-11), `getWritesDigest()`; a subclass
entry's `methods` and `constants` are maps with the modifiers (were lists of names), with `parent`, `writes`,
`accesses` (2026-12-11) and `runsConstructor` added;
`ClassHierarchy::traitMembers()` returns the members by kind. Internal: `DeclarationScanner::WRITES`, `DeclarationScanner::ACCESSES`. Behaviour:
`ClassHierarchyValueExtension` answers a key ending in `Finality::WRITES` with the writes digest; the hierarchy facts
store's format is 3.

Changed 2026-12-11 (what the index does not read, [class-hierarchy.md](class-hierarchy.md#what-the-index-does-not-read-2026-12-11)):
removed `HierarchyAnswer::isComplete()` and `FinalityAnswer::INCOMPLETE`; added `Finality::canonicalName(string
$class): string`, `Finality::canonicalClass(ClassReflection $class): ClassReflection` and
`ClassHierarchy::canonicalName()` (the original of a literal `class_alias()`); later the same day
`Finality::canonicalName(…, ?Scope $scope = null)`, `canonicalClass(…, ?Scope $scope = null)` (tracking the
resolution on the scope), `Finality::aliasDependency(string $class)`, `Finality::ALIASES`,
`ClassHierarchy::aliasDigest()`, and `Finality::declaredIn(string $file)` / `ClassHierarchy::declaredIn()` (the named
class-likes a file declares in code that may run). Behaviour: an `eval`, an unreadable `class_alias()` and code that cannot run are not
read; every `Finality` answer about an alias is its original's, the dependency staying on the asked name;
`ClassHierarchyValueExtension` answers a key ending in `Finality::ALIASES` with the alias digest of the name; the
hierarchy facts store's format is 5 (6 since the accesses).

Changed 2026-12-11 (the order of effects within a statement, [general-semantics.md](general-semantics.md#the-order-of-effects-within-a-statement-2026-12-11)):
added `Ir\Leaf::isSplit()`, `Ir\Leaf::getCompleted()` (the assignments the leaf applies: all of them, or for a split
leaf only the statement's root assignment) and the constructor's `bool $split = false`; internal `Ir\Operation`,
`Ir\Assignment`, `Values::assignment()` is public. Behaviour: `TerminatingOperations::throwsAt()` is asked for a clone
or include where it runs within its statement, on the state after the operands before it, and only on the paths
reaching it; an assignment changes the locals and fields where it runs; a `throw` or `exit` nested in an expression
ends the paths taking it. `TraceHooks::leaf()` is still asked once per statement, at its end. A consumer reading the
IR sees the new nodes in `Leaf`-free positions of a program (`SummaryBuilder` output) and must skip what it does not
know.

Added 2026-12-11 (the scope pass's leftovers, [general-semantics.md](general-semantics.md#the-scope-passs-leftovers-trait-contexts-a-files-top-level-the-body-holding-a-position-2026-12-11)):
`ScopeFacts::inContext(string $context): ?ScopeFacts`, `VariableEffects::ofStatements(array $stmts, ?int
$phpVersionId = null)`, `VariableEffects::STATEMENTS_NAME`, `VariableEffects::declarationsAt(int $start, int $end):
list<Declaration>`; internal `ScopeFacts::ofContext()`. Behaviour: a trait method's walk fed through `ScopeFeed::feed()`
or kept from a `ScopeStage` also fills the tier of the class it was walked for; the joined tier answers as before.

Changed 2026-12-11 (the positions of a body entered inside a try, [general-semantics.md](general-semantics.md#the-positions-of-a-body-entered-inside-a-try-2026-12-11)):
no signature changes. Behaviour: a position that may throw in a body the composer enters while a try is open in a
caller leads into that try's catches and `finally` (was only the tries of its own body); a domain sees more paths
entering such a catch.

Changed 2026-12-11 (the protocol of a presence test, [general-semantics.md](general-semantics.md#the-protocol-of-a-presence-test-2026-12-11)):
internal `Ir\PropertyAccess::__construct($fetch, string $kind, ?Expr $value = null)` (was `bool $write`), `getKind()`
and the kinds `READ`, `WRITE`, `ISSET`, `READ_SET`, `UNSET`. No public signature changes. Behaviour: a domain's
`ConditionOutcomes::assume()` is also asked for the test of each element or property `isset()`, `empty()`, `??` and
`??=` reach through (`isset($container[$key])`, `isset($object->property)` true and false), the right operand of `??`
and the write of `??=` are entered on `!isset($left)` true, or `!isset($left) || $left === null` true where the
place's container may be an object (split by the core into two paths), the skipping arm on it false; `offsetGet()` and
`__get()` of a tested place run only on the paths its test held on, `isset()` of a property runs `__isset()` (was
`__get()`), `unset()` of a property `__unset()` (was `__get()`), `??=` of an element `offsetSet()`.

Changed 2026-12-11 (a loop's condition after each run, [general-semantics.md](general-semantics.md#a-loops-condition-after-each-run-2026-12-11)):
internal `Ir\Loop::getStep()` and the constructor's eighth parameter; a `do` loop's body no longer holds its condition.
No public signature changes. Behaviour: `TraceHooks::condition()` is asked for a `while` or `for` loop's condition on
the paths reaching the loop and on each path ending a run; `ConditionOutcomes::assume()` with the condition false on the
paths leaving after a run (and a `do` loop's); the condition's calls, and a `for` loop's step expressions, run after
each run, a `continue` included.

Changed 2026-12-11 (the catch variable bound, [general-semantics.md](general-semantics.md#the-catch-variable-bound-2026-12-11)):
internal `Ir\TryNode::getVariables()` and the constructor's fifth parameter. No public signature changes. Behaviour: a
catch's variable holds `ValueId::UNKNOWN` on the paths entering the catch (was what it held before the try).

Added 2026-12-11 (per-position domain hooks, [general-semantics.md](general-semantics.md#per-position-domain-hooks-2026-12-11)):
`Compose\PositionEffects` (`assigned(Expr $assignment, Frame, PathState): PathState`, `called(CallLike $call, Frame,
PathState): PathState`, `splitLeaf(Ir\Leaf $leaf, Frame, PathState): PathState`, optional on a domain's `TraceHooks`,
as `ConditionOutcomes` is), `Ir\CallSite::inSplitLeaf()` and the constructor's third parameter. Behaviour: hooks not
implementing the interface see no change; one implementing it is told a split statement's calls and assignments where
they run and the statement at its end in `splitLeaf()` instead of `leaf()`, left only `Leaf::getCompleted()`, and the
assignments of a `for` loop's step and a `switch` case's condition in `assigned()`. A dependent's `TracingApiTest`
lists `PositionEffects` when it implements it.

Added 2026-12-12 (step 8, [general-semantics.md](general-semantics.md#step-8-strong-updates-and-thiss-fields-2026-12-12)):
`Compose\PathState::withFieldReplaced(string $object, string $name, array $ids): self`, `PathState::MUST` (a local
prefix joins intersect), `Compose\Values::OBJECTS` (the heap key of the object marks), `Values::created()`,
`Values::handedOut()`, `Values::handedObjects()`, an optional `?ReflectionProvider` last parameter of
`Values::assigned()` and `Values::assignment()` (without it every store adds, as before). Behaviour: a store into a
declared plain property of one known, unescaped object replaces what the field held; the core keeps `$this`'s fields
(`ValueId::ENTRY`), but a field whose read the domain answers (`TraceHooks::value()`), which stays the domain's; no
store into an object handed to unread code replaces.

Added 2026-12-12 (an abstract method joins its implementations, [general-semantics.md](general-semantics.md#an-abstract-method-joins-its-implementations-2026-12-12)):
`Compose\Composer::followImplementations(?Hierarchy\Finality $finality): void`, `Composer::getValueDependencies():
list<array{class-string<Hierarchy\ClassHierarchyValueExtension>, string}>`, `Composer::MAX_IMPLEMENTATIONS`.
Behaviour: none for a composer not handed a `Finality`; with one, in a closed project a call of an abstract method on
the traced object or a receiver of a known class runs the join of the implementations the class hierarchy lists, and
`TraceHooks::mayOverride()` is not asked for a call whose join is complete.

Added 2026-12-14 (a foreach over known items unrolled, [design-rulings.md](design-rulings.md#a-foreach-over-known-items-runs-once-per-item-owner-confirmed-2026-12-14)):
`Compose\TraceHooks::iteratedItems(Expr $expr, Frame $frame): ?array` (the items, key and value, of each array a
foreach over anything but a literal of literal keys may iterate (one with an unpacked item included), `list<list<array{Expr, Expr|null}>>`, null when unknown);
`Frame::withBoundLocals()` takes null for a local bound to nothing; internal `Ir\Unrolling` (replacing the array
`Ir\Loop::getUnrolled()` returned). Behaviour: a foreach whose body leaves early nowhere and writes no loop variable
runs its body once per item, in order, of each array the hooks answer (at most `Unrolling::MAX_ITEMS` arrays of at
most as many items each) as of an array literal in its head; a value variable destructured under literal keys is
unrolled too, each variable bound to the item's value at its keys; a literal's key written again keeps its place and
takes the later value, a numeric string key is the integer PHP makes of it. Hooks answering null see no change but
those two.

Changed 2026-12-14 (the class hierarchy's snapshot named to PHPStan's workers in an ini file of `PHP_INI_SCAN_DIR`,
[class-hierarchy.md](class-hierarchy.md#invalidation)): `Hierarchy\ClassHierarchy::ENVIRONMENT` removed; internal
`ClassHierarchy::reference()` (the snapshot this process prepared, `<pid>:<path>`), `ClassHierarchy::WORKER_SETTING`,
`ClassHierarchy::scanDirectories()`. Behaviour: no environment variable is put, a spawned worker loads the main
process's container.
