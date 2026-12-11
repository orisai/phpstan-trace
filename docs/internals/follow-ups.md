Maintainer documentation; the user-facing guide is ../../README.md.

# Follow-ups

Open work on the core only, by area, the most valuable first. Sites are named by class and method, never by line;
re-check an entry against the code before acting on it. User-visible gaps are in [tracing.md](tracing.md#known-limitations);
the owner's decisions are in [design-rulings.md](design-rulings.md). Open work of the dependents that only needs the
core's API is in their own follow-ups (orisai/phpstan-nette and orisai/phpstan-spaghetti `docs/internals/follow-ups.md`).

- [The core plan](#the-core-plan): the composer on the facts, steps 7–10, the consumers still to move
- [Scope tier and scope pass](#scope-tier-and-scope-pass): trait methods per using class, a file's top level, the
  typer's syntax lookups
- [Composer](#composer): positions inside an entered body, a loop condition evaluated after a run, what a statement
  exposes after its operands, later-invoked callables, a project-wide call index, the parent of the traced object, `goto`,
  generators, values carrying per-field presence
- [Class hierarchy](#class-hierarchy): properties and abstract methods of the core
- [Deduplication with the dependents](#deduplication-with-the-dependents)
- [Blocked on upstream](#blocked-on-upstream)
- [Deferred by the owner](#deferred-by-the-owner)

## The core plan

The migration order is [general-semantics.md](general-semantics.md#5-migration-order); steps 1–6 have landed on the
core side.

- **The composer on the scope tier (step 5's composer half).** The composer still runs an arm PHPStan proves dead
  (`Arm` is not asked before `TraceHooks::condition()`), evaluates a loop condition once before the loop, and binds
  no catch variable (`Composer::tryNode()`): the facts answer all of these. An answer change, reviewed as "at least as
  precise" (owner, 2026-11-30). Design:
  [step 5](general-semantics.md#step-5-the-core-side-phpstan-decides-what-the-syntax-cannot-2026-11-30), "What remains
  for steps 6 and later".
- **Steps 7–9** ([what remains](general-semantics.md#step-6-the-core-side-object-identity-2026-11-30), "What remains
  for steps 7–9"):
  - step 7, the consumers' clone models: a domain states what a clone copies (`CallEffect::cloned()`), such as a
    component-model container's deep clone of its children; the forms domain's clone is open today (question 4 of
    step 6, confirmed 2026-12-04; phpstan-nette's follow-ups, "Forms");
  - step 8, strong updates and the traced object's own fields (B2, B3, B6, decision 6.6): field stores and reference
    groups still unite (`PathState::withField()`, `Values::toLocal()`) and `$this`'s fields are not kept. An answer
    change;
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
- **Undecided at the scope tier**: `??=`, nullsafe short-circuits and `assert()` decide nothing yet.

## Scope tier and scope pass

From [the scope pass moved for the template value typer](general-semantics.md#the-scope-pass-moved-for-the-template-value-typer-2026-12-05);
phpstan-nette's read point and typer are the askers.

- **A trait method per using class.** The scope tier of a trait method joins the using classes walked so far, so a
  consumer asking mid-run sees an order-dependent join; phpstan-nette's read point takes the syntax tier there. A view
  per completed context (`ScopeFacts` per context) makes it order-independent.
- **A file's top level.** No shared `{main}` facts: phpstan-nette's typer walks a script observing only (its top level
  is not fed) and its read point keeps facts of its own. `VariableEffects::ofStatements()` would let both share one.
- **The typer's syntax lookups.** The facts do not answer which function-like of a file holds a position, nor list
  array items and method receivers among the expressions a body keeps, so phpstan-nette's `ScopeValueTyper` keeps
  `locate()`, `wanted()` and `context()` as `NodeFinder` selections (its `variable-effects-inventory.md`, "The template
  value typer on the core's scope pass").

## Composer

- **Positions inside an entered body.** A call the composer enters is one position of the caller's try: its catch
  sees the paths before and after the call and what the body throws by itself, not the paths at the body's own
  positions that may throw, so a callee undoing an effect it made before a throw is not seen half-way
  ([general-semantics.md](general-semantics.md#the-composer-enters-a-catch-from-the-positions-of-its-try-2026-12-06)).
  Exact would be a position throw of the callee's own positions leaving the body while a try of a caller is open
  (a count of open tries across activations instead of per activation), dropped past the outermost one.
- **A loop condition evaluated after a run.** `ConditionOutcomes` enters a while or for loop's body on its condition
  and the paths skipping the loop on it false; the paths leaving after a run of the body assume nothing, because the
  composer evaluates the condition once, before the loop (its calls are not repeated per run either). Exact would be
  the condition evaluated again on each path ending a run (its effects run, its false outcome assumed on the way
  out), which `ConvergingState` domains would see as one more way into the fixpoint; a `do` loop's condition
  likewise. `assert()` is assumed true as PHPStan narrows, with no switch for production (`zend.assertions` off):
  the owner's ruling of 2026-12-07, "Keep it matching" ([general-semantics.md](general-semantics.md#the-outcome-a-branch-is-entered-on-2026-12-06)).
- **What a statement exposes, after its operands.** The order within a statement is the composer's
  ([general-semantics.md](general-semantics.md#the-order-of-effects-within-a-statement-2026-12-11)); still once per
  statement, at its end: `TraceHooks::leaf()`, the exposure of a scope to an include, `eval()` or `extract()`, the
  callables a statement creates, the observer. `empty($o[i])` and `$o[i] ?? x` call `offsetExists()` then
  `offsetGet()`, which the IR does not hold.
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
- **Abstract methods**: an abstract method on the trace's own abstract entry class runs nothing (`Composer::dispatch()`,
  optimistic); with the index it is the join of the known implementations.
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
