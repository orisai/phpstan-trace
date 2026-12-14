Maintainer documentation; the user-facing guide is ../../README.md.

# Design rulings

The rulings about the core, made while it lived in orisai/phpstan-nette and moved here with it; the earlier ones are in
[that package's rulings](https://github.com/orisai/phpstan-nette/blob/v1.x/docs/internals/design-rulings.md).

- **No backward compatibility before the first release** (2026-11-17, the owner's rule for every orisai PHPStan
  package): an option, class or behaviour is removed or renamed outright.

## The tracing core's public API, 2026-11-29

- **The domains use only the core's public API** (applying "The tracing core is framework-neutral" to the extraction
  of the core, [trace-extraction.md](https://github.com/orisai/phpstan-nette/blob/v1.x/docs/internals/trace-extraction.md)): no class outside `Tracing` depends on a core class
  `tests/Architecture/TracingApiTest.php` does not list; the listed classes are those without `@internal`, so a new
  core class is internal until it is added there and a widening is always a deliberate edit of that file. The core's
  neutral support lives in `Tracing\Support`, which the core rule covers (`Composer\InstalledVersions` allowed; since
  2026-11-29 it lives in `trace/` as `OriPhpstan\Trace` and depends on no Nette package).
- **Tests of a dependent reading the core's internals use an ignore, not a public test seam** (coordinator's default,
  2026-11-29): a pin over `SummaryBuilder` or `Ir\Node` in phpstan-spaghetti is a test of internals, not API; its
  PHPStan configuration ignores the internal-class use for that test only.

## The tracing core's names and options, 2026-11-29

- **The core's keys are `orisai.trace.*`** (owner, 2026-11-29: "rename the tracing keys in config to orisai.trace.* as
  proposed. phpstan-spaghetti should have its own keys under orisai.spaghetti"): services, tags, options, result-cache
  meta keys, the `traceDump` rule identifier and the store directories (`%tmpDir%/orisai-trace/…`) of the core are
  named `orisai.trace.*`; the model words and `dumpTrace()` live in `OriPhpstan\Trace\Model` and
  `OriPhpstan\Trace\Testing`. The core validates its own options (`Tracing\TraceConfiguration`), never through
  Nette's `Configuration`. The table of every renamed name is in [trace-extraction.md](https://github.com/orisai/phpstan-nette/blob/v1.x/docs/internals/trace-extraction.md#step-1-every-name-that-changes).
- **`latte.firstPartyPaths` is removed, the first-party code is the configured `paths`** (owner, 2026-11-29: "replace
  and remove the latte.firstPartyPaths option. Before release, we don't really want compatibility for library users.
  Btw, do we still need this option or is it the same as analysed paths?"). Answered: its default was `%paths%`, which
  every domain's universe already reads (`RegistrationIndex`, `ComponentAddIndex`, `CallInjectsIndex`,
  `EventAppendIndex`, the discovery build); no user configuration set it, only tests (whose analysed files are not
  their first-party code) and this library's own analysis (paths on the command line). It is not PHPStan's analysed
  set: paths given on the command line do not narrow it (a run over a few files must draw the line where a
  whole-project run does, and the stores key on it), and `excludePaths` stay inside it (a vendored library excluded
  from the analysis was first-party before and stays so; subtracting them would change answers). So no option: one
  core service, `orisai.trace.projectPaths` (`Tracing\ProjectPaths`, `%paths%`), gives every domain the set; a test
  overrides the service's argument.


## General semantics in the core, 2026-11-30

The owner agreed with the proposal of [general-semantics.md](general-semantics.md) ("I agree with the proposal.") and
its decisions stand as recommended; they bind this package:

- **A method call on a held object is a core modification event**: an unknown method is a possible modification, a
  method PHPStan knows to be pure modifies nothing; a domain's model says only how (what child, what clause).
- **The core does not carry non-object values** (SQL strings) as core semantics; a value extension point is added only
  once the query experiment proves the need.
- **Every fact carries a tier** (certain / possible / never) and a reason.
- **phpstan-spaghetti takes the core's variable effects** and keeps its include graph, contexts, headers and markers; it
  does not adopt the composer.
- **Steps 1–4 and 6 of the migration are byte-identical** (old definitions reproduced as named selections over the
  facts, proven by a differential run); steps 3b, 5, 7 and 8 are reviewed as "at least as precise".
- **The unsound answers found are fixed in their own step, not reproduced.**
- **Cloning covers every way an object is copied** (added to the identity work, steps 6 and 7): explicit `clone`,
  PHP 8.5's clone-with, the immutable withers of PSR-7 messages, `Nette\Http\UrlImmutable`, `DateTimeImmutable` and
  readonly classes, the mutable twins, and copies made by the engine or a library.

## The variable effects' open questions of step 1, 2026-11-30

Coordinator's recommendation, owner said: agree with the proposal (general-semantics.md, "Step 1 landed" and "Step 2's
requests and step 3 landed"):

- **PHP 8.5's `clone($o, [...])` is the language construct**, though PHP-Parser parses it as a function call named
  `clone`: a read of `$o` (no may-write), producing a new object, reason `cloneWith`.
- **A variable passed directly as an argument stays a possible read at the syntax tier** (a by-reference parameter does
  not read); the scope tier makes it certain.
- **`compact()` of literal names (nested literal arrays included) reads exactly those variables**; an argument that is
  not a literal reads every variable.
- **A tier means "given that the point runs"**: a certain effect of a branch's statement is certain where it is; whether
  the branch runs is the control flow's question.
- **Effects that exist only so the old checks reproduce** (never-tier look-alikes of a scope access or a write) are
  marked for removal in step 3b and are not removed before.

## The consumers' requests after step 3, 2026-11-30

Coordinator's defaults (the owner said "Next steps as you please"), reported to the owner 2026-11-30
([general-semantics.md](general-semantics.md#the-first-consumers-requests-landed-2026-11-30)):

- **One `finally` block serves every way out** (sound, imprecise: a path that returned may continue after the try);
  duplicating the block per continuation is the fix once an answer needs it.
- **Literal conditions are the scope tier's** (`while (true)`, `if (false)`): no second constant evaluator in the syntax
  tier; PHPStan decides them through `ScopeSink` (step 5's increment).
- **An annotation sits at the node carrying it**, wherever PHP-Parser puts the comment; what it means (types the write
  after it, the variable before it) is the consumer's.
- **Implicit throws only at calls, includes and evals** at the syntax tier; `$a / $b` with no effect around shares a
  position with its neighbours.
- **`use (&$x)`, `global`, `static` anywhere make every answer about that variable possible** until identity (step 6)
  knows where the closure is held and when it may run.
- **A write through an offset or property of a defined value is a modification, not a reaching write**; the earlier
  write still reaches. A consumer blaming the line of the modification asks with `$throughs`.
- **What PHP does is the effect, never a look-alike**: a qualified `Foo\extract()` is a user function and has no
  effect, `call_user_func('compact')` reads nothing; a consumer locates such calls through `VariableEffects::calls()`,
  not through an effect.
- **A consumer's knowledge of a call or include enters the answers as `Assumptions`** (certain / possible / no write per
  operation and variable), replacing the operation's own effects on that variable; the same object carries the domain
  call effects of step 6.

## The scope tier's open questions of step 4, 2026-11-30

Coordinator's defaults, reported to the owner 2026-11-30 (owner-confirmed 2026-12-04, below;
[general-semantics.md](general-semantics.md#step-4-the-core-side-the-scope-tier-2026-11-30), "Open, with examples"):

- **A by-reference argument without an out type defines the variable** (PHP creates it as `null`): at the scope tier
  the reaching set after `unpromised($q)` no longer holds "undefined at entry" for `$q`, while the writes before the call
  still reach (`$q = 1; unpromised($q);` reaches both). Whatever the parameter's kind: PHP creates the variable for
  every by-reference parameter (`createsNewVariable` or `readsArgument`).
- **With throughs, the only base write on every path is CERTAIN**: `$seen = []; $seen[] = $x;` gives the write CERTAIN
  and the append POSSIBLE. A base write is a write, a may-write, an assumed write, or a write through that defined an
  undefined variable; a write through that modified a defined value is not one. Undefined on some path, two base
  writes, or a partial answer keep every write POSSIBLE.
- **A parameter PHPStan models itself without an out type stays POSSIBLE in the core** (`sort($a)`, `end($a)`,
  `array_push($a, …)`): a consumer stating the write certain does so through `Assumptions`, deciding from
  `ArgumentScope`'s separate facts (how it is passed, its out type's source, whether PHPStan wrote it back), not from
  the tiers.

## The identity facts' defaults of step 6, 2026-11-30

Coordinator's defaults where the owner has not ruled, reported to the owner 2026-11-30
([general-semantics.md](general-semantics.md#step-6-the-core-side-object-identity-2026-11-30), "Questions for the
owner"); the owner's rulings of 2026-11-30 (a method call on a held object is a modification event, an unknown method
a possible one, a pure one none; tiers on every fact; a clone its own object) are applied as ruled.

- **A new object is unreachable from outside until it escapes**: an unknown constructor does not escape the object it
  builds (it does escape its arguments and runs unknown code).
- **Offset and property reads are reads**: `offsetGet()`, `__get()` and hooks are not modification events; an offset
  write on an object is `offsetSet()`, a POSSIBLE modification running unknown code, and so is iterating an object.
- **An object from outside stands for the value whatever it is** (it may be no object); an unlisted field is unknown
  (an object from outside, the same on the next read until something may change it).
- **At the syntax tier a clone's `__clone()` is unknown**: the copy's fields may be replaced (the same children
  POSSIBLE) and unknown code runs; the scope tier knows a class without `__clone()`; a body's `__clone()` is read by
  whoever states the clone's `CallEffect` (the core reads no other body).
- **A pure or immutable method declared to return `static` or its own class returns a copy or its receiver**, POSSIBLE
  both, unless a `CallEffect` decides.
- **`use (&$x)`, `global`, `static` and by-reference parameters are refined in the identity facts only**: `flow()`'s
  answers keep the step-3 default (bound by reference: POSSIBLE everywhere), so no existing answer changes.
- **`CallEffect::terminates()` ends the path in the identity facts only**; the flow's stopping points come from the
  scope tier's `never` types. Superseded 2026-12-04: given with the assumptions, it ends the path in the flow as well
  (`VariableEffects::flow(Assumptions)`), and the composer ends it through `Compose\TerminatingOperations`.
- **Open, kept explicit** (decided 2026-12-04, below): whether `flow()` and `objects()` follow the project's
  `treatPhpDocTypesAsCertain` by default; the one internal write-back adapter (`Facts\WriteBackAdapter`) unchanged; a
  `for` with an initialisation still decides no first iteration.
- **The scope pass needs a walk its caller provides** (`Facts\ScopeWalk`); the adapter over PHPStan's internal
  `NodeScopeResolver::processStmtNodesInternal()` and the store of one pass per body are designed, not built: moving
  `ScopeValueTyper` changes phpstan-nette, so it is the next step with its checklist.


## The coordinator's defaults since 2026-11-30, owner-confirmed 2026-12-04

The owner (2026-12-04: "I generally agree with everything including your recommendations on how to resolve
questions") confirmed the defaults the sections above report; they are rulings now:

- **The scope tier follows the project's `treatPhpDocTypesAsCertain` by default.** Built: the core takes the setting once,
  as an argument of `orisai.trace.scopeFeed` (`%treatPhpDocTypesAsCertain%`); the feed hands it to every body it feeds
  (`ScopeFacts::followPhpDocTypes()`, internal; `treatsPhpDocTypesAsCertain()` says it), and `ScopeFacts::flow()`,
  `objects()`, `conditionAt()` and `loopAt()` follow it when their flag is null. The explicit flag stays (tests, a
  consumer wanting one tier on purpose); facts no configured feed has fed answer as before (native types only).
- **The internal write-back adapter is acceptable** (`Facts\WriteBackAdapter`, PHPStan's `VariableAssignNode`). PHPStan
  2.4.0 offers no public way to know it wrote an argument back at a call: `SideEffects::writesParameter()` says what a
  callee's declaration may write, not what the walk wrote back ([phpstan-2.4.md](phpstan-2.4.md)).
- **A `for` with an initialisation stays undecided on its first iteration.**
- **An unknown constructor does not escape the object it builds** (it escapes its arguments and runs unknown code).
- **`offsetGet()` and `__get()` are reads**, not modification events.
- **A pure `getSelf(): static` on a mutable class returns a copy or its receiver**, POSSIBLE both, unless its body or a
  model decides.
- **Consumers drop findings at stopping points the facts prove unreachable** (`StoppingPoint::getRuns()` NEVER).
- The other defaults of the sections above (one `finally` for every way out, literal conditions the scope tier's,
  annotations at their node, implicit throws only at calls, includes and evals, by-reference bindings possible
  everywhere in `flow()`, what PHP does as the effect, `Assumptions`, the by-reference definition, the only base write
  certain, PHPStan-modelled parameters possible, a new object unreachable until it escapes, an object from outside
  standing for any value, `__clone()` unknown at the syntax tier, `CallEffect::terminates()`) are confirmed as well.

## Exits and the catches a termination reaches, 2026-12-05

Coordinator's defaults, reported to the owner 2026-12-05 ([general-semantics.md](general-semantics.md#an-exit-is-never-caught-2026-12-05)):

- **`CallEffect::terminating()` without a class means "exits or throws any class"**: a catch around it, even of
  `Throwable`, POSSIBLY takes it; an operation known to exit is stated with `exiting()` (never caught, no `finally`).
  The old call keeps its edges (every catch reached), so no consumer's answer moves but the stopping point's
  `getCaught()`.
- **A termination stating where its path goes takes its block's throw edge and the "after" part of the throw edge of
  every block leading only to it**: the positions between the previous effect and the operation throw nothing the
  operation does not (implicit throws only at calls, includes and evals); the earlier effects of the try keep their
  own throw positions.

- **The class hierarchy of a catch is the consumer's, through `CatchResolver`** (the owner's decision of 2026-12-04/05
  that the visible effect for includes waits for PHPStan): `CallEffect::throwing()`/`exiting()` are opt-in, the old
  `terminating()` keeps every catch reached; the scope tier decides by PHPStan's classes (`PhpstanCatchResolver`) when
  a feed fed the facts, the syntax tier by name unless the assumptions give a resolver.
- **A finally on a termination's way goes on outwards from its end for every path through it** (sound, imprecise, as
  one finally block serves every way out); a copy of the block per way out is the fix once an answer needs it.

## A project or a library is PHPStan's `projectType`, 2026-12-04

- **`orisai.trace.packageType` and the root `composer.json` `type` are replaced by `%projectType%`** (owner,
  2026-12-04: "Use phpstan's seting"): PHPStan 2.4.0's `parameters.projectType`, `closed` a project and `open` (its
  default) a library, is the one setting; `Support\PackageType` keeps its `PROJECT`/`LIBRARY` answer, built from it.
  The option is removed without an alias; `TraceConfiguration` rejects it with a message naming `projectType`. The
  value is part of every store's salt as a PHPStan parameter (`PhpstanConfigSalt`; PHPStan does not list it in
  `parametersNotInvalidatingCache`). The accepted consequence: an application keeping the default `open` is a library,
  so its tests count as usage (in orisai/phpstan-nette a `new Probed()` in a test makes an inject not configured
  possible); the READMEs tell an application to set `projectType: closed`.

## The class hierarchy's open questions, 2026-12-06

- **Test doubles count by default, one switch** (owner, 2026-12-06: "Agreed", to the recommendation in phpstan-nette's
  `docs/internals/closed-project-combinations.md`): `orisai.trace.countTestDoubles` stays `true` by default and covers
  generated doubles (PHPUnit, Mockery, Prophecy) and hand-written ones (a subclass in test code) alike; it is a regular
  option, no longer experimental. A "certain" finding must be provable under stated assumptions, and test code is code
  that runs; with `false` a widened answer says so in its tip ("Its test doubles are not counted.").
- **A file listed by name stays in the hierarchy index even when excluded** (owner, 2026-12-06: "Keep it"): a file
  entry of `paths`, `scanFiles` or the test paths is registered by PHPStan without consulting the excluder, so its
  classes exist for PHPStan and a subclass declared there counts; a file of a walked directory the scan excluder
  matches is left out, as PHPStan ignores it ([class-hierarchy.md](class-hierarchy.md#excludepaths)).

## A foreach over known items runs once per item

A field added per item of a known array is added for certain only when the loop is run once per item.

- **The domain answers the items, the core unrolls** (`TraceHooks::iteratedItems()`): nothing domain-specific in the
  core; it asks for the items of any iterated expression but a literal of literal keys (`[...$a, ...$b]` is asked), and
  the domain knows them scope-free (a class constant, a local or parameter it can prove holds one array) or by PHPStan's
  type of the expression at the loop. An answer is several arrays where the array may be one of several: the body runs
  once per item of each, and the paths of all arrays join, so an item in every array is run on every path and one in
  some on some.
- **Only under the conditions the unrolling already checks**: the body leaves early nowhere (no `break`, `continue`,
  `return`, `throw`, `goto` or `yield` of its own) and writes no loop variable; at most `Unrolling::MAX_ITEMS` (8)
  arrays of at most as many items. A call in the body that may throw ends the path, as anywhere: a path after the loop
  ran every item, one caught around the loop may have run some only. Otherwise the loop runs as any other.
- **A destructured value variable is bound per variable** to the item's value at the literal keys leading to it
  (`[$caption, $key]`, `['k' => $a]`), to nothing where the value is no array literal holding them; a computed or
  negative key or a by-reference item leaves the loop not unrolled.
- **Items run as PHP builds the array**: a key written again keeps its place and takes the later value (`['a' => 1,
  'a' => 2]` runs once, with 2), a numeric string key is the integer PHP makes of it; a negative key leaves the array
  not unrolled (the next integer key PHP gives after it depends on the PHP version).
- **A value is an expression evaluating to the same anywhere** (a literal, a class constant of a class named, an enum
  case, an array of them) or unknown: the hooks' answer is read where the loop runs, so a value written elsewhere and
  depending on its place is not handed over.

## No per-run value enters the key of PHPStan's container

PHPStan folds the environment into the key of its compiled container, so a per-run value there makes every run's
spawned workers compile a container of their own.

- **The channel**: an ini file in a directory the main process adds to `PHP_INI_SCAN_DIR`, which PHPStan leaves out of
  the key (its own restart points it at a temporary file); a `SpawnedRunner`'s subprocesses keep `-d`.
- **What the pid was for still holds**: the main process never reads a snapshot, neither its own nor one an inherited
  ini file names, and takes any other out of `PHP_INI_SCAN_DIR` before naming its own; a worker reads only its main
  process's.
- **A worker is a process the naming process spawned running PHPStan's worker command**: the pid of the setting is
  the parent of the process or the parent's parent (PHPStan starts a worker through a shell), and the command line is
  `worker` with the `--port` and `--identifier` options PHPStan's worker command requires; PHPStan has no container
  parameter telling a worker. Where the system tells no parent (no `posix` and no `/proc`) the command line alone
  decides. A setting of a finished run or one a nested main process inherits is read by none.
- **A snapshot directory with the path separator is not named**: `PHP_INI_SCAN_DIR` splits at it, so the workers
  build the hierarchy of their own.
- Pinned by `WorkerSnapshotSpawnTest` (forked and spawned workers: the second of two runs compiles no container, a
  stale snapshot an inherited ini file names is read by none, the workers read their main process's, PHPStan's worker
  command line, a snapshot directory with the separator) and `WorkerSnapshotBindingSpawnTest` (the processes reading
  a snapshot, directly and through a shell, of a finished run, not a worker).
