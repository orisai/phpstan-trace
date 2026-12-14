Maintainer documentation; the user-facing guide is ../../README.md.

# Follow-ups

Open work on the core, by area, the most valuable first: what, why, where to start. Sites are named by class and
method; re-check an entry against the code before acting on it. User-visible gaps are in
[tracing.md](tracing.md#known-limitations), the semantics the items extend in [semantics.md](semantics.md). Open work
of the dependents that needs only the core's API is in their own `docs/internals/follow-ups.md` (orisai/phpstan-nette,
orisai/phpstan-spaghetti).

- [Facts in the composer](#facts-in-the-composer)
- [Scope tier and scope pass](#scope-tier-and-scope-pass)
- [Composer](#composer)
- [Class hierarchy](#class-hierarchy)
- [Deduplication with the dependents](#deduplication-with-the-dependents)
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
  application first and land it only when it is affordable; the answers must be at least as precise.
- **Strong updates beyond one known object.** What: a store replaces the field also for a field of a clone (one id
  for every clone a statement makes), of an allocation whose `new` ran again, of a domain's object, through `__set()`
  or a set hook, for an element of a property and for a static property. Why: each is a weak update today. Where to
  start: the field model of `Composer`; only when a consumer needs it.
- **Clone models of the consumers.** What: a domain states what a clone copies (`CallEffect::cloned()`), such as a
  component-model container's deep clone of its children. Why: the forms domain's clone is open. Where to start:
  phpstan-nette's follow-ups, "Forms".
- **Locals carrying shapes for properties and handler parameters.** What: a property path is a `Place`, a handler
  parameter is bound to the fired object's id, later modifications of a mutable, not cloned object reach the local
  answer. Why: local answers must carry the shape and its later modifications. Where to start: `CallEffect::creatingChild()`
  models for the adds and `ObjectFacts::modifiedBetween()` in place of phpstan-nette's `ReadPoint::holders()`/`aliasOf()`;
  needs the clone models above.
- **Consumers still on their own mechanisms.** What: move them onto the facts. phpstan-nette: `HandlerEnds`,
  `ReadPoint::leaves()`/`holders()`/`aliasOf()`, `SubmitterContext::leaves()`, `AttachmentTraceHooks::exactOf()`,
  `VisibleAdds`' printed keys, `ComponentAddExtractor::computeVariableOrigins()`, `TemplateEffects`' name-keyed
  identities, `RegistrationRecognizer::localAliases()`, receiver typing from held allocations in `CallResolver`
  (replacing `AssignedValueTyper::receiverClass()`); phpstan-spaghetti: its follow-ups, "The core's facts, the
  consumers left". Why: one definition of a write, a read and an identity for every package. Where to start: each
  move keeps the answers byte-identical, proven by a differential run of the old and new mechanism side by side.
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

## Class hierarchy

- **Properties of non-final classes.** What: pin a protected or public `$this->x` to the lexical class's property when
  no subclass redeclares it. Why: only a private one is pinned (`DeclaredClasses::ownPrivate()`). Where to start:
  `Finality` and `DeclaredClasses`.
- **A call index of public members.** What: who calls a public method or writes a public property from outside the
  class's hierarchy. Why: the dependents read only the hierarchy. Where to start: the project-wide call index above.
- **Trait visibility changes.** What: read `m as protected;` (a visibility change without an alias). Why: the method
  keeps the trait's visibility in the index.
- **The warm cost of the index in an open project.** What: cut the ~30 ms per warm run left of the 47 ms
  ([class-hierarchy.md](class-hierarchy.md#invalidation)): listing the scanned directories ~9 ms, hashing the files,
  reading their facts and assembling the index ~20 ms. Where to start: cache the assembled index under the inputs
  digest beside the snapshot, so the main process loads it instead of assembling.

## Deduplication with the dependents

- **One runner, salt and store.** What: the core's `ForkedRunner`, `PhpstanConfigSalt` and validated store replace
  phpstan-spaghetti's `Summary\WalkRunner`, `SummarySalt` and `WalkDependencies` and phpstan-nette's three stores. Why:
  `WalkRunner` has the same design (a queue, results through files, a redo in the main process, OPcache off, SIGKILL).
  Where to start: each in its own commit with its package's invalidation tests (phpstan-spaghetti's
  `SummaryInvalidationTest`, phpstan-nette's spawn tests).

## Per-process reuse of traces

What: two designs, both core changes in `Composer` ([measured](tracing.md#per-process-reuse-of-traces): about
2–2.5 % of a first run, the constructor prefix about 0.3 %). Why: they are the only way to fewer body walks of a first
run. Where to start: after the facts work above; both together:

1. reuse a provisional answer in a later generation where every question it consulted is cut as it was (a tree path
   computed 7 times in one first run with the same answer, each time with the same forms question cut; 10 % of the
   tree's body entries on the generated application);
2. a `Composer` forked after the constructor (`Composer::fork()` with the domain hooks' own copy), so the traces of one
   class share the constructor prefix (≈7 % of tree and forms entries).

## Later features

- **The merged walk.** What: one walk for every domain. Why: it saves at most 12 % of the core's body walks (counted
  with `tools/semantics/instrument.php` on the generated application: 12,620 body walks, 11,106 if each body were
  walked only as often as its busiest domain walks it); the walks repeat because one domain enters a body from many
  states, not because several domains walk it. Where to start: the last item, after everything else.
- **The query-builder domain** (database packages). What: the first new consumer of the facts. Where to start: entry
  points at every body creating a builder (`objects()` with `CREATED_BY_CALL` from a `CallEffects` of
  `select()`/`command()`), a caller index for returned builders, `CallEffect` models for every builder method
  (modifies the receiver, returns it), the clause's presence per path (tiers). It needs no syntax walk of its own.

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
