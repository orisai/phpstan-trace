Maintainer documentation; the user-facing guide is ../../README.md.

# Follow-ups

Open work on the core, by area, the most valuable first: what, why, where to start. Sites are named by class and
method; re-check an entry against the code before acting on it. User-visible gaps are in
[tracing.md](tracing.md#known-limitations), the semantics the items extend in [semantics.md](semantics.md). Open work
of the dependents that needs only the core's API is in their own `docs/internals/follow-ups.md` (orisai/phpstan-nette,
orisai/phpstan-spaghetti).

- [Facts in the composer](#facts-in-the-composer)
- [Facts](#facts)
- [Scope tier and scope pass](#scope-tier-and-scope-pass)
- [Composer](#composer)
- [Includes](#includes)
- [Consumers](#consumers)
- [Public API](#public-api)
- [Object identity](#object-identity)
- [Class hierarchy](#class-hierarchy)
- [Deduplication with the dependents](#deduplication-with-the-dependents)
- [Memory of a build at one process](#memory-of-a-build-at-one-process)
- [Per-process reuse of traces](#per-process-reuse-of-traces)
- [Later features](#later-features)
- [Blocked on upstream](#blocked-on-upstream)

## Facts in the composer

- **The composer on the scope tier.** What: skip an arm PHPStan proves dead. Why: the composer still runs it, as `Arm`
  is not asked before `TraceHooks::condition()`. Where to start: `Composer` runs a `ScopePass` over
  `ScopeWalks::ofBody()` for each first-party body it enters (vendor bodies stay at the syntax tier) and skips an arm
  whose condition `ScopeFacts::conditionAt()` answers with the other outcome, before `TraceHooks::condition()`. It
  changes `Composer::__construct()` (the walks and the pass as arguments; every dependent constructing a composer
  patches its call) and adds a PHPStan walk per entered body to every trace. Profile that cost on the generated
  application first and land it only when it is affordable; the answers must be at least as precise
  ([the scope tier](semantics.md#the-scope-tier)).
- **The core combines conditions.** What: `TraceHooks::condition()` is asked only for domain atoms; the core combines
  `!`/`&&`/`||` and PHP's comparisons (loose `==`, non-strict `in_array()`) through `AssumedOutcomes` and skips the arm
  the scope tier proves dead. Why: a domain still decides whole conditions. Where to start: `Composer::branch()`.
- **One definition of a write in the composer.** What: `Compose\Values::assigned()` decides locals from the facts'
  `effectsAt()`. Why: it still reads `Ir\Leaf::getAssignments()`. Where to start: rewrite on the facts,
  byte-identical first.
- **A closure's creation in evaluation order.** What: an IR node creating the closure where PHP evaluates it, so a
  by-value capture never needs `CallableComposition::capturingBefore()`. Why: a closure is created at its call or its
  statement, and before an assignment only when both are in one flat program, so
  `[function () use ($x) {…}, $c && ($x = …)]` (the assignment in an arm, the closure outside it) takes the capture
  late. Where to start: with "What a statement exposes, after its operands" below.
- **Every write of a frame the trace does not run.** What: what a variable of such a frame may hold, for the closures
  written there, counts every write (`foreach`, `list()`, a `catch`, a write through a reference, `global`, `static`).
  Why: `Composer::writesOf()` reads only `$x = …`, so `$r = &$x; $r = $other;` before `function () use ($x) {…}` leaves
  `$other` out. Where to start: the facts' `VariableEffects::effectsOn()` with `Values` of each write's value.
- **Writes of a closure run after its frame returned.** What: what a closure run once its creating frame returned
  assigns to a variable it captures by reference reaches the closures sharing the variable (the callable value's
  field). Why: `Composer::capturedBack()` writes back only into a running frame, so a second run of such a closure
  misses the first run's write. Where to start: `CallableComposition::runClosure()`.
- **The generic part of `TraceHooks::boundaryCall()` as a `CallEffect`.** What: the composer reads a domain's
  `CallEffects` for the receiver returned, a creation and the callables run or kept; `boundaryCall()` keeps the domain
  part. Why: each domain models the generic part itself.
- **Receiver typing from held allocations.** What: `Dispatch\CallResolver` types a receiver from the held
  allocations, then `DeclaredClasses`, then the scope. Why: other receivers are typed through
  `TraceHooks::receiverClass()`, which phpstan-nette answers with `AssignedValueTyper`.
- **Per-body effect summaries** (a callee modifies its argument). What: a layer in the composer, keyed like answers
  and under `Support\OpenQuestions`. Why: the facts stay intra-body, so they need no cycles or budgets.
- **Strong updates beyond one known object** ([strong updates](semantics.md#strong-updates-and-fields)). What: a store
  replaces the field also for a field of a clone (one id for every clone a statement makes), of an allocation whose
  `new` ran again, of a domain's object, through `__set()` or a set hook, for an element of a property and for a static
  property. Why: each is a weak update today. Where to start: the field model of `Composer`; only when a consumer needs
  it.
- **Clone models of the consumers.** What: a domain states what a clone copies (`CallEffect::cloned()`), such as a
  component-model container's deep clone of its children. Why: the forms domain's clone is open. Where to start:
  phpstan-nette's follow-ups, "Forms".
- **Locals carrying shapes for properties and handler parameters.** What: a property path is a `Place`, a handler
  parameter is bound to the fired object's id, later modifications of a mutable, not cloned object reach the local
  answer. Why: local answers must carry the shape and its later modifications. Where to start:
  `CallEffect::creatingChild()` models for the adds and `ObjectFacts::modifiedBetween()` in place of phpstan-nette's
  `ReadPoint::holders()`/`aliasOf()`; needs the clone models above.
- **Keyed domain states and per-domain hooks.** What: keyed domain states, a hooks set, id namespaces such as
  `tree:cmp:`, an observer list and a budget per domain, a single-domain walk unchanged. Why: several domains in one
  walk. Where to start: the contracts on `TraceHooks` and `Composer`; the stores' format versions bump once.
- **Undecided at the scope tier: `??=` and nullsafe short-circuits.** What: decide them. Why: in PHPStan 2.4 every
  node a rule is handed for them answers the narrowed view: the place of `$maybe['k'] ??= …` (`array<string, int>`)
  answers `isset()` true, a nullsafe receiver (`?DateTime $n` in `$n?->setTimestamp(…)`) answers `DateTime`. Only
  PHPStan's internal `NullsafeMethodCallExpressionNode`/`NullsafePropertyFetchExpressionNode` carry the receiver's real
  type (`getCalledOnType()`, `getCalledOnNativeType()`); nothing carries the place's of `??=`. Where to start: a second
  internal adapter beside `Facts\WriteBackAdapter` for the nullsafe operator, an upstream request for `??=`; the
  builder's labels are ready (`CONDITION_NULLSAFE` with the receiver as the condition, `CONDITION_COALESCE` with the
  place).

## Facts

- **Remove the legacy look-alikes.** What: delete `tests/Unit/Facts/LegacyWriteChecks.php`, the NEVER-tier look-alikes
  in `VariableEffectsBuilder` (a first-class `extract(...)`, two-argument `parse_str()`, `unset()` of a place no local
  holds, call-time `&` on no place, clone-with's may-write, `compact()`'s read of every variable with literal names)
  and `SelectionDifferentialTest`. Why: they exist only so the old checks reproduce. Where to start: once no consumer
  needs a selection's old answer.
- **A by-reference argument of a callee the trace does not know.** What: a local handed to a call whose callee is not
  resolved (a dynamic name, a method of a receiver of unknown class) may hold any object after it. Why: the composer
  widens a local only for a callee declaring the parameter by reference (`Composer::passedByReference()`), so
  `$unknown->m($x)` keeps what `$x` held. Where to start: measure the findings it opens before deciding.
- **The locals of a script are globals, beyond the bodies the composer enters.** What: a call the trace does not
  follow (an unresolved dynamic callable, vendor code) may write a script's locals through `global`/`$GLOBALS`; the
  facts and the selections see no such write, nor one of a function the composer enters; a method handed no traced
  value is not entered, so its `global` writes are not seen either; the array items a body keeps for a bound variable
  are kept under the top level's name whether or not the top level keeps that array. Why: the composer reaches them
  only in bodies it enters; a blanket possible write at every unfollowed call opens the forms of every benchmark
  script. Where to start: a project callee's own
  `global`/`$GLOBALS` effects (`VariableEffects::globals()`) at the top level's calls.
- **`$GLOBALS` arguments at the scope tier.** What: resolve the arguments of `f($GLOBALS['x'])`. Why: only the body's
  own effects are resolved. Where to start: `ScopeFeed`/`ScopeFacts`, when a consumer asks.
- **The first iteration of a `for` with an initialisation.** What: decide it. Why: PHPStan hands the `For_` callback
  the scope before the initialisation and no public node carries the one after it. Where to start: an upstream node or
  another internal adapter.
- **Throw positions from PHPStan's throw points.** What: the scope tier takes a body's throw points from PHPStan. Why:
  the syntax whitelist `VariableEffectsBuilder::cannotThrow()` decides both tiers. Where to start: `ScopeFeed` at the
  return statements node (`StatementResult::getThrowPoints()`).
- **A finally block per continuation.** What: duplicate the finally block per way out. Why: one block serves every way
  out, so a path that returned may continue after the try (sound, imprecise;
  [one finally block](semantics.md#one-finally-block-for-every-way-out)). Where to start: `VariableEffectsBuilder`,
  once an answer needs it.
- **Dynamic side-effects extensions.** What: ask them for a call. Why: they may answer more widely than the
  declaration, but their registry is internal, so `ScopeFeed::listedEffect()` does not ask them. Blocked on a public
  registry upstream.

## Scope tier and scope pass

- **The expressions a body keeps.** What: `VariableEffects::values()`, the value expressions of the body in evaluation
  order, each with its role (`ASSIGNED` the right side of `=`, `=&` and a compound assignment, `ITEM` an array item's
  value, `ARGUMENT` an argument's value, `RECEIVER` a method call's object), recorded by the effects pass where it
  already visits them, the function-likes the body declares excluded as `calls()` excludes them. Why: phpstan-nette's
  `ScopeValueTyper::wanted()` selects these with a `NodeFinder` of its own; the facts list assignments and calls but
  not array items or receivers. Where to start: only when a second asker appears (phpstan-spaghetti selects no such
  expressions); the typer's own filter (a receiver that is not `$this`) stays its own. The gain is one `NodeFinder`
  pass per typed body.

## Composer

- **What a statement exposes, after its operands.** What: an `Ir\Operation` for an include or `eval()` and an
  `Ir\CallSite` for `extract()`, exposing the scope where it runs, and the callables a statement creates
  (`Leaf::getCreated()`) each applied at a position of its own. Why: these are still applied once per statement, at
  its end (`TraceHooks::leaf()` or `PositionEffects::splitLeaf()`), as is the observer. Where to start: only when an
  asker meets such a statement; over phpstan-nette's `tests/Unit` (3,268 tests) 191,229 statements run, 165 are split,
  none of them exposes a scope or creates a callable, 12 have an observer.
- **The calls of a statement that is not split.** What: tell `PositionEffects::called()` every call where it is made.
  Why: a domain reading an effect off a call's syntax reads it at the end of an unsplit statement, after its other
  calls: phpstan-nette's Latte domain reads `$this->seen($this->template->setFile($f), $this->template->render())` as
  a render without `$f`. Where to start: the cost is a hook call per call per path for a domain implementing the
  interface; it moves when such a domain needs it (phpstan-nette's follow-ups).
- **Callables invoked later.** What: a callable handed to a call or stored where the trace does not follow it runs
  "at any later point": before every later observation of the path, or as a deferred arm the domains join where the
  path ends. Why: it runs there once, as an arm, today; the same deferred arm would run a closure escaping into a
  property or an array element (today it runs nowhere unless the class calls it) and a component factory where the
  component is requested. Where to start: `isImmediatelyInvokedCallable()` and `keptCallables()` already tell the two
  apart.
- **A project-wide call index.** What: the call sites of the whole project. Why: in a `closed` project an uncalled
  public method still runs as a way in (`Lifecycle::external()`), and no body can name its callers. Askers:
  phpstan-nette's attachment rule (a body judged for every caller passing a detached component), its outside adds,
  its cross-class handlers. Where to start: the class hierarchy's per-file facts and value dependencies.
- **The parent of the traced object.** What: an identity for the parent. Why: `$this` of a class appending a handler
  is never the traced object, also when the appender is the firing object's parent, so `$this['grid']` there is not
  the entry.
- **`goto`.** What: split the body at its labels into blocks, a forward jump an arm skipping to the label's block, a
  backward one a loop over the blocks between. Why: a body using `goto` is read as an opaque call. Where to start:
  `Composer::loop()`, which repeats a body until its locals stop growing.
- **Generators iterated later.** What: run a generator kept in a local where it is iterated. Why: it opens what it is
  handed at the call today. Where to start: the generator value keeps its call's bound arguments (as a callable value
  keeps its captures), and the iteration sites (`foreach`, `iterator_to_array()`, `yield from`,
  `current()`/`next()`/`send()`) run it with them.
- **Per-field presence carried by a value.** What: a record value of named fields, each `present`, `maybe` or
  `missing` with a cause per field. Why: form values and ORM entities whose select narrows the loaded properties;
  phpstan-nette's forms implementation is only the intra-procedural case. Where to start, domain-neutral:
  - a producer hook: an expression whose result is a record value (`getValues()`, a repository's `select()`);
  - carriage by the trace: the record flows through assignments, returns, arguments of followed calls and properties
    of traced objects; several producers join per field (`present` only if present in all);
  - guards as path-state facts keyed by record and field: `isset()`, `??`, `array_key_exists()`/`property_exists()`,
    a comparison with null, a domain predicate narrow a field to `present` on the true arm; an early return or throw
    keeps the narrowing, joins meet it;
  - a judge at read sites: `missing` certain, `maybe` possible, with the producer's cause.

## Includes

- **Run the include targets in the including frame.** What: run the targets' code instead of handing their variables to
  `exposed()`. Why: an included file's effects on its includer are opaque. Where to start: `Composer::includeReach()`;
  `IncludeAnswer` already names the targets.
- **An included file's reads answered from its includers' traces.** What: a contract for the bodies running a file.
  Why: a file's reads depend on what each includer's scope holds, which `IncludeResolver` does not say. Where to start:
  beside `Includes\IncludeResolver` and `MethodSummaries::includeAnswer()`.

## Consumers

Work in the dependents for which the core's API is ready.

- **Consumers still on their own mechanisms.** What: move them onto the facts. phpstan-nette: `HandlerEnds`,
  `ReadPoint::leaves()`/`holders()`/`aliasOf()`, `SubmitterContext::leaves()`, `AttachmentTraceHooks::exactOf()`,
  `VisibleAdds`' printed keys, `ComponentAddExtractor::computeVariableOrigins()`, `TemplateEffects`' name-keyed
  identities, `RegistrationRecognizer::localAliases()`; phpstan-spaghetti: its write and read sets, the include index
  (`IncludeDefinedVariableRule::indexOf()`/`readsAfter()`), `certainRegion()`,
  `HeaderOutputCaughtCollector::isCaught()`, `IncludeReach::readsFirst()` (its follow-ups, "The core's facts, the
  consumers left"). Why: one definition of a write, a read and an identity for every package. Where to start: each move
  keeps the answers byte-identical, proven by a differential run of the old and new mechanism side by side.
- **phpstan-nette: `Compose\ConditionOutcomes` in `AttachmentTraceHooks`.** Why: its clone guards stay unproven
  without it. Where to start: on `$form->getParent() === $c` true (either side, `$c` one object on the path), record
  every object `$form` may be as a child of `$c` (a synthetic child `"\0parentOf:" . $child` in the component tree, so
  `formsUnder()` finds it); on `isset($c['name'])` (a literal name, `$c` one object) refuse the true outcome where the
  tree holds the name NEVER; a removal of the form or anything opening `$c`'s tree drops the synthetic child;
  `lookup(X::class, false) === $c` is no proof (an ancestor). `ComponentTreeModel::withTree()` becomes public.
- **phpstan-nette: `Compose\PositionEffects` in the attachment and Latte domains.** Why: an assignment before a
  render, or an attachment earlier in the same statement, is answered less precisely than as separate statements.
  Where to start: `AttachmentTraceHooks` sets a local's exact object in `assigned()`; `LatteTraceHooks` reads a template
  variable's assignment in `assigned()` and a render in `called()`; `leaf()`/`splitLeaf()` skip what was told.
- **phpstan-nette: abstract methods.** What: call `Composer::followImplementations()` where a composer is built with a
  `Finality` and record `getValueDependencies()` beside `getReadFiles()`
  ([abstract methods](semantics.md#abstract-methods-join-their-implementations)). Why: abstract methods then run their
  implementations in a closed project, and `HierarchyOverrides::mayOverride()` drops its abstract arm.
- **phpstan-nette: shared `{main}` facts and trait methods per using class.** Why: the read point falls back to the
  syntax tier for a trait method and builds its own `{main}`. Where to start: `Bodies::ofStatements()` returns
  `VariableEffects::ofStatements()`, `ScopeValueTyper::locate()` uses `declarationsAt()`, and `ReadPoint::addedBefore()`
  asks `ScopeFacts::inContext($class)` with `ScopeWalks::ofBody()` staged for the using class.
- **phpstan-spaghetti: a top level's facts from `VariableEffects::ofStatements()`** in `FileFlow` and `FileVariables`.
  Why: one set of facts per statement list across the walks of one parse.
- **phpstan-spaghetti: an always-throwing include as `CallEffect::throwing()`.** Why: it is stated as `terminating()`.
  Where to start: once PHPStan can type an include's throws, `FileFlow::assumeTerminating()` states the classes of
  `IncludeEnds` as `ThrownClass::orSubclass()`.
- **Known wrong answers of the old definitions**, to fix as each consumer moves (what PHP does). The core's facts,
  selections and composer answer each of them; the dependents' own walks do not:
  - `$x = new A(); try { f(); } catch (B $x) {}` leaves an A or a B: phpstan-spaghetti's include read index
    (`IncludeDefinedVariableRule`) takes the catch as a certain rebind; phpstan-nette's `ValuesOrigin` (the tip of
    `FormValueReadRule`) and the Latte `AssignedValueTyper` do not see the catch;
  - a closure's local is not the outer one: phpstan-nette's `TemplatePathResolver::assignedValues()` and `ValuesOrigin`
    read the closure's assignments as the outer local's;
  - `$form->foo = 1` modifies, does not rebind: phpstan-nette's `ValuesOrigin` takes it as a rebind;
  - `foreach ($others as $form)` rebinds, and may run no time: phpstan-nette's `ValuesOrigin` and
    `TemplatePathResolver` do not see the rebind, phpstan-spaghetti's index takes it as certain;
  - `$s = new A(); $s->run(); $s = new B(); $s->run();` calls `A::run()` then `B::run()`: phpstan-nette's
    `ComponentAddExtractor::computeVariableOrigins()` joins every write of a local;
  - a `@var` on a later statement does not type an earlier call: phpstan-nette's `AssignedValueTyper`;
  - an include or `extract()` may rewrite any local: phpstan-spaghetti's index knows no `extract()`, phpstan-nette's
    `ValuesOrigin`, `TemplatePathResolver` and `AssignedValueTyper` keep the local;
  - an arrow function or a closure's `use` reads the outer local: phpstan-spaghetti's index does not see the read;
  - an early `return` or a branch makes what follows conditional: phpstan-spaghetti's index takes a write in a branch
    as certain;
  - a later iteration sees what an earlier one wrote: phpstan-spaghetti's index does not see a read before the include
    in a loop; phpstan-nette's `ValuesOrigin`, and its component existence when the local is rebound to an object the
    trace does not name (a parameter), take the first iteration only.

  Arrays are values, `$count = $count + 1` reads first, `[$rows[$i]] = [1]` reads `$i`: answered by every package.
  Where to start: each package's variable-effects inventory.
- **One first-party definition.** What: the core's `ProjectPaths` + `VendorBoundary` (realpaths, excluded paths inside)
  for every package, phpstan-spaghetti's "not analysed" finding staying its own rule. Why: phpstan-spaghetti's
  `FileUniverse` (lexical, excluded paths outside) disagrees, and phpstan-nette duplicates `VendorBoundary::ofPaths()`
  (`FirstPartyPaths`, `ComponentAdds::isFirstParty()`). Open: whether to adopt it.
- **A shared per-file pass for the domains' indexes.** What: each index registers the node kinds it recognises in one
  pass and reads the facts for aliases and origins. Why: 10.2 of 24.5 first-run passes are domain indexes walking
  every file ([measured](semantics-measurements.md#syntax-walks-of-a-first-run)).

## Public API

- **The dependents read the facts queries.** What: phpstan-spaghetti's write and read sets and phpstan-nette's
  `ReadPoint` read `Facts\VariableEffects`, `ControlFlow` and the scope tier instead of walking the syntax; each
  dependent adds the classes to its `TracingApiTest` when it starts reading them.
- **Remove the dependents' reaches into internals.** What: make the answers public on a core class or move the logic.
  Why: phpstan-nette's `ComponentTreeTraceHooks` uses `Compose\ArrayLocals::literal()`, `targets()`, `isKept()`, and
  `StatementMentions` uses `Summary\ScopeAccess::of()`, both baselined there. Where to start: `ArrayLocals`,
  `ScopeAccess`.

## Object identity

- **Native `WeakMap` once PHP 7.4 support is dropped.** What: replace the int-keyed maps with a `WeakReference` and
  `===`. Why: they exist only because the PHP 7 polyfill costs ~70 times an array access and leaks values referencing
  their key. Where to start: `SharedRichParser::$owners`, `DeclarationMemo`.

## Class hierarchy

- **Properties of non-final classes.** What: pin a protected or public `$this->x` to the lexical class's property when
  no subclass redeclares it. Why: only a private one is pinned (`DeclaredClasses::ownPrivate()`). Where to start:
  `Finality` and `DeclaredClasses`.
- **A call index of public members.** What: who calls a public method or writes a public property from outside the
  class's hierarchy. Why: the dependents read only the hierarchy. Where to start: the project-wide call index above.
- **The warm cost of the index in an open project.** What: cut the ~30 ms per warm run left of the 47 ms
  ([class-hierarchy.md](class-hierarchy.md#invalidation)): listing the scanned directories ~9 ms, hashing the files,
  reading their facts and assembling the index ~20 ms. Where to start: cache the assembled index under the inputs
  digest beside the snapshot, so the main process loads it instead of assembling.

## Deduplication with the dependents

- **One validated store.** What: phpstan-nette's three stores validate their entries through the core's
  `Support\RecordedDependencies` and salt them through `Support\InferenceInputs`, as phpstan-spaghetti's walks do. Why:
  one definition of when a kept answer is current; it saves no measurable time. Where to start: each store in its own
  commit with phpstan-nette's spawn tests.

## Memory of a build at one process

- **A serial build in one forked worker.** What: with one process and `pcntl`, `ForkedRunner` runs the jobs in one fork
  instead of the main process. Why: the main process keeps what the build inferred (PHPStan's reflection and its own
  caches, a heap of about 1.1 GB after a first build of the generated application against 0.36 GB with eight workers)
  and the analysis worker forked from it inherits it. The analysis then warms its reflection itself, so measure the time
  against the memory first. Where to start: `ForkedRunner`'s serial case.

## Per-process reuse of traces

What: two designs, both core changes in `Composer` ([measured](tracing.md#per-process-reuse-of-traces): about
2–2.5 % of a first run, the constructor prefix about 0.3 %). Why: they are the only way to fewer body walks of a first
run. Where to start: after the facts work above; both together:

1. reuse a provisional answer in a later generation where every question it consulted is cut as it was (a tree path
   computed 7 times in one first run with the same answer, each time with the same forms question cut; 10 % of the
   tree's body entries on the generated application);
2. a `Composer` forked after the constructor (`Composer::fork()` with the domain hooks' own copy), so the traces of one
   class share the constructor prefix (≈7 % of tree and forms entries).

## Releases of PHPStan

- **A check of the installed PHPStan against the newest release checked.** What: a table of the checked releases and a
  test apart from the suite failing on a newer patch release, in a CI job no status check requires. Why: the internal
  symbols of [phpstan-2.4.md](phpstan-2.4.md) may change in a patch release, which the `~2.4.0` constraint installs.
  Where to start: the same check of orisai/phpstan-spaghetti (`tests/Releases/`, the table in its
  `docs/internals/phpstan-internals.md`).

## Later features

- **The merged walk.** What: one walk for every domain. Why: it saves at most 12 % of the core's body walks
  ([measured](semantics-measurements.md#syntax-walks-of-a-first-run)); the walks repeat because one domain enters a
  body from many states, not because several domains walk it. Where to start: the last item, after everything else.
- **The query-builder domain** (database packages). What: the first new consumer of the facts. Where to start: entry
  points at every body creating a builder (`objects()` with `CREATED_BY_CALL` from a `CallEffects` of
  `select()`/`command()`), a caller index for returned builders (call sites and RETURN events), `CallEffect` models for
  every builder method (modifies the receiver, returns it), the clause's presence per path (tiers). It needs no syntax
  walk of its own. String values for SQL text would need a value-lattice extension point per local (join, widen, the
  domain's value), added only once the domain proves PHPStan's constant-string unions insufficient.

## Blocked on upstream

- **The internal write-back adapter** (`Facts\WriteBackAdapter` on PHPStan's internal `VariableAssignNode`) goes once
  PHPStan says which by-reference arguments the walk wrote back and whether the callee promised it
  ([phpstan-2.4.md](phpstan-2.4.md#upstream-requests)).
- **Reports to file** ([phpstan-2.4.md](phpstan-2.4.md#upstream-requests)): the unbounded recursion of
  `VarTagTypeRuleHelper::isValidSuperType()` on a recursive alias
  ([draft](upstream-reports/var-tag-type-rule-helper-recursion.md)) and a node after a file's top-level walk
  ([draft](upstream-reports/file-end-node-request.md), which lets phpstan-spaghetti drop its own end inference).
- **The recursive `while` in the smoke fixture.** What: add the `while` reassigning a
  `__recursive<list<list<__recursion>>>` to `tests/Unit/Facts/Fixtures/ScopeFeed/recursive.php`. Why: it hangs
  PHPStan 2.4.0 under bleeding edge (`OverlappingArrayUnionRule::areToldApart()`), fixed upstream after 2.4.0. Where to
  start: once the PHPStan floor includes the fix.
