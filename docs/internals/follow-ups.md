Maintainer documentation; the user-facing guide is ../../README.md.

# Follow-ups

Open work on the core only, by area, the most valuable first. Sites are named by class and method, never by line;
re-check an entry against the code before acting on it. User-visible gaps are in [tracing.md](tracing.md#known-limitations);
the owner's decisions are in [design-rulings.md](design-rulings.md). Open work of the dependents that only needs the
core's API is in their own follow-ups (orisai/phpstan-nette and orisai/phpstan-spaghetti `docs/internals/follow-ups.md`).

- [The core plan](#the-core-plan): the composer on the facts, steps 7–10, the consumers still to move
- [Scope tier and scope pass](#scope-tier-and-scope-pass): the expressions a body keeps
- [Composer](#composer): what a statement exposes after its operands, later-invoked callables, a project-wide call index, the parent of the traced object, `goto`,
  generators, values carrying per-field presence
- [Class hierarchy](#class-hierarchy): properties and abstract methods of the core
- [Deduplication with the dependents](#deduplication-with-the-dependents)
- [Blocked on upstream](#blocked-on-upstream)
- [Deferred by the owner](#deferred-by-the-owner)

## The core plan

The migration order is [general-semantics.md](general-semantics.md#5-migration-order); steps 1–6 have landed on the
core side.

- **The composer on the scope tier (step 5's composer half).** The composer still runs an arm PHPStan proves dead
  (`Arm` is not asked before `TraceHooks::condition()`): the facts answer it. A loop's condition is evaluated after each
  run and the catch variable is bound since 2026-12-11. An answer change, reviewed as "at least as
  precise" (owner, 2026-11-30). Design:
  [step 5](general-semantics.md#step-5-the-core-side-phpstan-decides-what-the-syntax-cannot-2026-11-30), "What remains
  for steps 6 and later". What it takes (2026-12-11): the composer holds no scope tier of the bodies it enters; under
  decision 6.4 (every first-party body, one scope pass per body per process) `Composer` would run a `ScopePass` over
  `ScopeWalks::ofBody()` for each first-party body it enters (vendor bodies stay at the syntax tier), then skip an
  arm whose condition `ScopeFacts::conditionAt()` answers with the other outcome, before `TraceHooks::condition()`.
  That changes `Composer::__construct()` (the walks and the pass as arguments, every dependent constructing a
  composer patches its call) and adds a PHPStan walk per entered body to every trace, a cost to count on the
  generated application before it lands (the typer's passes, 108 on it, are the precedent). The owner (2026-12-12):
  wait until a profile says it is affordable.
- **Steps 7–9** ([what remains](general-semantics.md#step-6-the-core-side-object-identity-2026-11-30), "What remains
  for steps 7–9"):
  - step 7, the consumers' clone models: a domain states what a clone copies (`CallEffect::cloned()`), such as a
    component-model container's deep clone of its children; the forms domain's clone is open today (question 4 of
    step 6, confirmed 2026-12-04; phpstan-nette's follow-ups, "Forms");
  - step 8, strong updates and the traced object's own fields (B2, B3, B6, decision 6.6): built 2026-12-12
    ([general-semantics.md](general-semantics.md#step-8-strong-updates-and-thiss-fields-2026-12-12)). Left weak, each
    by design until a consumer needs more: a field of a clone (one id for every clone a statement makes), of an
    allocation whose `new` ran again, of a domain's object, through `__set()` or a set hook; an element of a property;
    a static property. A field of `$this` the domain names is the domain's (2026-12-12, owner to confirm). Whether a
    driver entering a public method should hand the core the fields its constructor wrote: answered no, the driver
    runs the constructor on the path (phpstan-nette's evidence in
    [general-semantics.md](general-semantics.md#step-8-strong-updates-and-thiss-fields-2026-12-12)), owner to confirm;
  - step 9, locals carrying shapes for properties and handler parameters (the owner's "local answers carry the shape"):
    needs steps 7 and 8, `CallEffect::creatingChild()` models for the adds and `ObjectFacts::modifiedBetween()` in place
    of phpstan-nette's `ReadPoint::holders()`/`aliasOf()`.
- **The consumers of steps 3–6 not moved yet.** phpstan-nette: `HandlerEnds`, `ReadPoint::leaves()`/`holders()`/
  `aliasOf()`, `SubmitterContext::leaves()`, `AttachmentTraceHooks::exactOf()`, `VisibleAdds`' printed keys,
  `ComponentAddExtractor::computeVariableOrigins()`, `TemplateEffects`' name-keyed identities,
  `RegistrationRecognizer::localAliases()`, and receiver typing from held allocations in `CallResolver` (replacing
  `AssignedValueTyper`'s `receiverClass()`). phpstan-spaghetti: its follow-ups, "The core's facts, the consumers left".
  Each move is byte-identical unless a ruling says otherwise ([design-rulings.md](design-rulings.md#general-semantics-in-the-core-2026-11-30)).
- **Step 10, keyed domain states and per-domain hooks**: the contracts of phpstan-nette's `trace-extraction.md`
  section 3 (keyed domain states, a hooks set, id namespaces such as `tree:cmp:`, an observer list, a budget per
  domain), a single-domain walk unchanged; the stores' format versions bump once.
- **Undecided at the scope tier**: `??=` and nullsafe short-circuits decide nothing; tried 2026-12-11 and stopped: in
  PHPStan 2.4.0 every node a rule is handed for them answers the narrowed view. The place of `$maybe['k'] ??= …`
  (`array<string, int>`), at its own node and at the assignment's, answers `isset()` true; a nullsafe receiver
  (`?DateTime $n` in `$n?->setTimestamp(…)`), at its own node and at the nullsafe node, answers `DateTime` (the handlers
  store the ensured result and the scope answers from it). Only PHPStan's internal virtual nodes
  `NullsafeMethodCallExpressionNode`/`NullsafePropertyFetchExpressionNode` carry the receiver's real type
  (`getCalledOnType()`, `getCalledOnNativeType()`), and nothing carries the place's of `??=`. Deciding them needs a
  second internal adapter beside `Facts\WriteBackAdapter` (an owner decision) for the nullsafe operator, and an upstream
  request for `??=`; the builder's labels are ready to add (the receiver as the condition, `CONDITION_NULLSAFE`; the
  place for `??=`, `CONDITION_COALESCE`). `assert()` has nothing to decide: whether it runs is `zend.assertions`, a
  runtime setting, and the code after it is entered on its condition true as PHPStan narrows (the ruling of
  2026-12-07).

## Scope tier and scope pass

- **The expressions a body keeps.** phpstan-nette's `ScopeValueTyper::wanted()` selects the expressions whose type a
  template sees (assigned values, array items, arguments, method receivers) with `NodeFinder`; the facts list
  assignments and calls but not array items or receivers. The typer's choice, so the core lists them only if a second
  asker appears ([general-semantics.md](general-semantics.md#the-scope-passs-leftovers-trait-contexts-a-files-top-level-the-body-holding-a-position-2026-12-11)).
  Re-checked 2026-12-11: phpstan-spaghetti selects no such expressions (its `NodeFinder` uses look for names, `goto`
  and a script's first statement), so there is still one asker. The design, when a second comes:
  `VariableEffects::values()`, the value expressions of the body in evaluation order, each with its role (`ASSIGNED`
  the right side of `=`, `=&` and a compound assignment, `ITEM` an array item's value, `ARGUMENT` an argument's value,
  `RECEIVER` a method call's object), recorded by the effects pass where it already visits them, the function-likes
  the body declares excluded as `calls()` excludes them (the typer walks `declarations()` for those, as its
  `NodeFinder` over the whole body reaches them). The typer's own filter (a receiver that is not `$this`) stays its
  own. Its gain is one `NodeFinder` pass per typed body, whose result the typer's store keeps anyway.

## Composer

- **What a statement exposes, after its operands.** The order within a statement is the composer's
  ([general-semantics.md](general-semantics.md#the-order-of-effects-within-a-statement-2026-12-11)), and a domain
  implementing `PositionEffects` is told a split statement's calls and assignments where they run
  ([per-position domain hooks](general-semantics.md#per-position-domain-hooks-2026-12-11)); still once per
  statement, at its end: `TraceHooks::leaf()` of an unsplit statement or `PositionEffects::splitLeaf()`, the exposure of a scope to an include, `eval()` or `extract()`, the
  callables a statement creates, the observer. Counted 2026-12-11 over phpstan-nette's `tests/Unit` (3,268 tests):
  191,229 statements run, 165 of them split (the only ones where the end differs from a position), none of the 165
  exposing a scope or creating a callable, 12 with an observer (which is told each call at its own position
  already). Nothing to gain until an asker meets such a statement; the design stays: an `Ir\Operation` for an
  include or `eval()`, and an `Ir\CallSite` for `extract()`, exposing the scope where it runs, and the callables a
  statement creates (`Leaf::getCreated()`) each applied at a position of its own where it is evaluated.
- **The calls of a statement that is not split.** `PositionEffects::called()` is asked only for a split statement's
  calls, so a domain reading an effect off a call's syntax still reads it at the end of any other statement, after
  the statement's other calls: phpstan-nette's Latte domain reads a `setFile()` only as a statement of its own, and
  `$this->seen($this->template->setFile($f), $this->template->render())` renders without `$f` (no assignment, so
  not split). Telling every call where it is made would let it read both there; its cost is a hook call per call per
  path for a domain implementing the interface, and it moves when such a domain reads the renders of every statement
  (an asker's decision, phpstan-nette's follow-ups).
- **Callables invoked later.** A callable handed to a call, or stored where the trace does not follow it, runs there
  once, as an arm; "at any later point" would run it before every later observation of the path, or as a deferred arm
  the domains join where the path ends (`isImmediatelyInvokedCallable()` already tells the two apart,
  `keptCallables()`). The same deferred arm would run a closure escaping into a property or an array element of the
  traced object, or of another object under a name that is not an `on<Event>` list (today it runs nowhere unless the
  class calls it), and a component factory where the component is requested.
- **A project-wide call index.** In a `closed` project an uncalled public method still runs as a way in
  (`Lifecycle::external()`); telling that nothing calls it, and naming the callers of a body, needs an index of the
  call sites of the whole project. Askers: phpstan-nette's attachment rule (a call inside a body judged for every
  caller passing a detached component), its outside adds (the objects a parameter is given), its cross-class handlers
  (only the appends of methods that run).
- **The parent of the traced object.** `$this` of a class appending a handler is never the traced object, also when
  the appender is the firing object's parent; an identity for the parent would let `$this['grid']` there be the entry.
- **`goto`.** A body using it is not read (an opaque call). Modelling it means splitting the body at its labels into
  blocks: a forward jump an arm skipping to the label's block, a backward one a loop over the blocks between, as
  `Composer::loop()` repeats a body until its locals stop growing.
- **Generators iterated later.** A generator kept in a local and iterated later in the same body opens what it is
  handed. Running it where it is iterated needs the generator value to keep its call's bound arguments (as a callable
  value keeps its captures) and the iteration sites (`foreach`, `iterator_to_array()`, `yield from`,
  `current()`/`next()`/`send()`) to run it with them.
- **Per-field presence carried by a value** (design note for phpstan-nette's ruling R3 of 2026-11-22; also wanted for
  ORM entities whose select narrows the loaded properties). A record value: named fields, each `present`, `maybe` or
  `missing`, with a cause per field the producer supplies. Domain-neutral extension points:
  - a producer hook: an expression whose result is a record value (`getValues()`, a repository's `select()`);
  - carriage by the trace: the record identity flows through assignments, returns, arguments of followed calls and
    properties of traced objects, so a read in a callee sees the producer's fields; several producers join per field
    (`present` only if present in all);
  - guards as path-state facts keyed by record and field: `isset()`, `??`, `array_key_exists()`/`property_exists()`, a
    comparison with null, a domain predicate (`$button->isSubmittedBy()`, a "was loaded" check) narrow a field to
    `present` on the true arm; an early return or throw keeps the narrowing, joins meet it;
  - a judge at read sites with the field state at the read: `missing` certain, `maybe` possible, with the producer's
    cause.

  phpstan-nette's forms implementation is the intra-procedural special case (a PHPStan type or the last assignment
  from `getValues()`, PHPStan's own narrowing and `SubmitterContext`).

## Class hierarchy

The index and `Finality` are built ([class-hierarchy.md](class-hierarchy.md)); `ScopeFeed::boundByCall()` and
phpstan-nette's attachment trace use it. The core's sites not using it yet (phpstan-nette's `closed-project-audit.md`,
T4 and T5):

- **Properties of non-final classes**: `$this->x` is pinned to the lexical class's property only when it is private
  (`DeclaredClasses::ownPrivate()`); a protected or public one could be pinned when no subclass redeclares it.
- **Abstract methods** (built 2026-12-12, owner: "I agree with you", yes for closed projects, no for open ones;
  [general-semantics.md](general-semantics.md#an-abstract-method-joins-its-implementations-2026-12-12)): the join is
  opt-in, `Composer::followImplementations()`. phpstan-nette's to adopt: call it where it constructs a composer with a
  `Finality`, record `Composer::getValueDependencies()` beside `getReadFiles()`, and drop its own "an abstract
  first-party method may always be overridden" arm (`HierarchyOverrides::mayOverride()`), which the composer no longer
  asks once the join is complete; an answer change for its abstract presenters and controls calling their abstract
  factories, reviewed then over its fixtures.
- What the dependents read of the hierarchy (2026-12-07, [class-hierarchy.md](class-hierarchy.md#what-the-dependents-read-2026-12-07)):
  the concrete subclasses, what each declares, whether constructing one runs the class's constructor, which may write a
  property, which access it at all (2026-12-11). Not offered: a call index (who calls a public method or writes a public property from outside the class's
  hierarchy, phpstan-nette's N10 for public members); a trait's `m as protected;` (a visibility change without an
  alias) is not read, the method keeps the trait's visibility.

- **The warm cost of the index in an open project** (measured 2026-12-08, [class-hierarchy.md](class-hierarchy.md#invalidation)):
  ~47 ms and +38 MB per warm run of phpstan-nette-benchmark, the same a closed project pays. The snapshot rewrite
  (~12 ms) is skipped since the snapshot is named by its inputs; the remaining ~30 ms are listing the scanned directories
  (~9 ms) and hashing the files, reading their facts and assembling the index (~20 ms). Cheaper: one facts-store file
  for the whole set instead of one per file (a format change, not done: the coordinator kept the facts-store format), or
  the assembled index cached under the inputs digest beside the snapshot (the main process would then load instead of
  assembling).
- **T1 in an open project** stays keyword-only: `ScopeFeed::boundByCall()` binds a listed side effect where the absence
  of an override is proven, which an open project never proves (decided 2026-12-08).

## Deduplication with the dependents

- **One runner, salt and store** (step 8 of phpstan-nette's `trace-extraction.md`): the core's `ForkedRunner`,
  `PhpstanConfigSalt` and validated store replace phpstan-spaghetti's `Summary\WalkRunner`, `SummarySalt` and
  `WalkDependencies` and phpstan-nette's three stores, each in its own commit with its package's invalidation tests
  (phpstan-spaghetti's `SummaryInvalidationTest`, phpstan-nette's spawn tests). `WalkRunner` has the same design
  (a queue, results through files, a redo in the main process, OPcache off, SIGKILL).

## Blocked on upstream

- **The internal write-back adapter** (`Facts\WriteBackAdapter`, PHPStan's `VariableAssignNode`, accepted by the
  ruling of 2026-12-04) goes once PHPStan says which by-reference arguments the walk wrote back and whether the callee
  promised it ([phpstan-2.4.md](phpstan-2.4.md#upstream-requests-for-the-owner-to-file), item 4; issue draft
  `variable-assign-node-api.md`).
- **Reports for the owner to file** ([phpstan-2.4.md](phpstan-2.4.md#upstream-requests-for-the-owner-to-file)): the
  unbounded recursion of `VarTagTypeRuleHelper::isValidSuperType()` on a recursive alias
  ([upstream-reports](upstream-reports/var-tag-type-rule-helper-recursion.md)) and a node after a file's top-level
  walk ([upstream-reports](upstream-reports/file-end-node-request.md), which lets phpstan-spaghetti drop its own end
  inference). The `OverlappingArrayUnionRule::areToldApart()` recursion is fixed upstream after 2.4.0 and needs no
  report.

## Deferred by the owner

- **Per-process reuse of traces and both reuse designs** ([measured](tracing.md#per-process-reuse-of-traces), about
  2–2.5 % of a first run, the constructor prefix about 0.3 %; step 11): deferred until other work is finished ("We can
  do both together once other work is finished",
  [general-semantics.md](general-semantics.md#the-owners-direction)). The two designs, each a core change in
  `Composer.php`:
  1. reuse a provisional answer in a later generation where every question it consulted is cut as it was (a tree path
     computed 7 times in one first run with the same answer, each time with the same forms question cut; 10 % of the
     tree's body entries on the generated application);
  2. a `Composer` forked after the constructor (`Composer::fork()` with the domain hooks' own copy), so the traces of
     one class share the constructor prefix (≈7 % of tree and forms entries).
- **The merged walk** (step 12): the last step, expected but not before everything else ("only bring back the 5th
  (merged walk) as very last", phpstan-nette's design rulings, "The profile of 2026-11-27, owner's answers"); it would
  save at most 12 % of the core's body walks ([general-semantics.md](general-semantics.md#4-the-shared-walk-revisited-counted)).
- **The query-builder domain** (step 13, database packages; phpstan-nette's `query-tracing-study.md`): a feature for
  later ("some features that we might build later", 2026-11-28), the first new consumer of the facts when it comes.
