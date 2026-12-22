Maintainer documentation; the user-facing guide is ../../README.md.

# Measurements of the general semantics

What the rules of [semantics.md](semantics.md) cost and change, measured. A count depends on the versions measured;
repeat a measurement before relying on its number.

## Method

- **A differential run**: the core's `src` before and after a change, each copied to a scratch directory and
  instrumented to log the decisions the change touches, run over the core's `tests/Unit` and over the dependents'
  (orisai/phpstan-nette, orisai/phpstan-spaghetti) `tests/Unit` and, where named, `tests/Integration`, with the core's
  `src` and `extension.neon` overlaid on their `vendor/orisai/phpstan-trace`. A new fixture traced by both shows what the
  old code answered.
- **The generated application**: phpstan-nette's `tools/profiling/generate.php 30 50 15 30 300` (565 analysed files,
  255,569 nodes), one process (`orisai.trace.buildWorkers: 1`, `maximumNumberOfProcesses: 1`), through
  `tools/profiling/run.sh`; its outputs compared by digest with the scratch paths removed (first run with `--debug`,
  priming and warm run with the result cache).
- **Node visits**: `tools/semantics/` (`instrument.php` counts every node a library `NodeFinder`/`NodeTraverser`, a
  hand-written recursive walker or `BodyNodes::find()` visits by caller, every `Composer::body()` walk with its hooks'
  class, the summary builds, `OpenQuestions::computing()`; `report.php`, `groups.php`, `merge-bound.php` read the dumps,
  `count-nodes.php` counts the analysed nodes). A pass is node visits ÷ analysed nodes.

## Syntax walks of a first run

On the generated application, first run, before the facts existed:

| Group | Node visits | Passes |
|---|---:|---:|
| domain per-file indexes | 2,613,409 | 10.23 |
| domain per-body and per-read walks | 1,349,186 | 5.28 |
| core summary and per-leaf re-walks | 1,259,688 | 4.93 |
| core syntax re-derived per question inside the walk | 1,029,875 | 4.03 |
| PHPStan inference re-run per body | 3,621 | 0.01 |
| **total** | **6,255,779** | **24.48** |

- The core's trace walks: 12,620 body walks of 860 distinct bodies (473,057 AST nodes, 1.85 passes); forms walk a body
  33 times on average, the component tree 7, Latte 3.2. A merged walk walking each body as often as its busiest domain
  does gives 11,106 walks: **a shared walk saves at most 12 %**, because one domain enters the same body from many
  states, not because several domains walk it. Fewer walks need per-process reuse of traces, not a shared walk.
- What a shared definition saves is the syntax re-derived inside and beside the walks: certain 6.3 passes (the core's
  per-question syntax and per-leaf re-walks), likely 3.5–5.3 (domain walks deciding general semantics), possible 8–9
  (one shared per-file pass for the domains' indexes): **6 to 21 of 24.5 passes** of a first run; nothing on a cold run
  with the stores kept (0.53 passes) or a warm run (0).
- Moving the core's three "assigned once" checks onto the variable effects: core per-question syntax 1,029,875 → 5,536
  visits, the effects pass adds 8,356 (it runs only for the bodies asked); library syntax walks 24.48 → 20.50 passes
  (−16 %), findings identical.

## The facts' differential tests

Each runs in the core's suite; the seed and sizes are the tests' own.

- **`SelectionDifferentialTest`**: each selection against the walk it replaced, over every PHP file of
  `tests/Unit/Fixtures`, `src` and `vendor` (about 2,650 files, 16,500 bodies, 135,000 decisions on PHP 8.4; the PHP 7.4
  profile's vendor alike): 0 differences.
- **`ControlFlowDifferentialTest`**: generated bodies (`GeneratedBodies`: every construct of the flow table nested three
  deep, writes through a logging call, by-reference may-writes, throwing calls, `match` and nullsafe on PHP 8) run for
  every input of 8 bits, observed writes and markers checked against reaching writes, `reaches()`, `ranBefore()`,
  `changedBetween()`. Seed 20261130: 300 bodies, 76,800 runs, 0 differences; seeds 1–6 with 1,000–1,500 bodies: 0. It
  bites: without the implicit exception edges 714 differences, without switch fall-through 3,589, without a loop's back
  edge 3,418, with a may-write replacing 123. With the literals the scope tier decides
  (`testTheScopeTierHoldsOnEveryRunWhereLiteralsDecide`): 0 differences, reaching sets with a write never observed
  557 → 209 (seeds 1–6 alike, about a third); swapped outcomes give 65,424 differences.
- **`ObjectDifferentialTest`**: generated bodies (`new`, copies, `clone`, field stores and reads, branches, loops,
  markers), every input of 6 bits, the held objects (`spl_object_id`) against `identitiesAt()`, `mustAlias()`/
  `mayAlias()`, `modifiedBetween()`, with pure markers and with every call unknown. Seed 20261130: 120 bodies, 2,178,048
  checks, 0 differences; seeds 1–3: 0. It bites: a clone taken for the original 6,288 differences, no site summaries
  2,376, every field update strong 440, a property write not a modification 6,352.

## The variable effects against the consumers' definitions

Selections over the facts compared with the definitions they replace, inside a PHPStan walk of the consumer's fixtures.

- phpstan-nette's `ReadPoint::changedBetween()` (1,398 files, 65,402 questions between top-level statements up to three
  apart): 3,197 differences at the syntax tier, 2,199 at the scope tier; the scope tier makes 1,000 of the 1,273
  by-reference may-writes exact (a by-value argument). The remaining by-reference ones are calls PHPStan does not resolve
  in the fixtures or calls that may indeed write. The others are the old definition's mistakes: a property write taken
  as a rebinding of the variable (118), a rebinding by `foreach`, `list()`, `catch`, `++`, `include`, `extract()` or
  `=&` not seen (613), a closure's local taken for the outer one (65), a by-reference capture's closure run by a later
  call not seen (715), or conservative (`unset()` of one variable changing every one, 499); 111 are domain events with
  no variable effect (`removeComponent()`, `unset($form['a'])`), the identity facts' to answer.
- phpstan-spaghetti's output-writer attribution (380 files, 777 decisions): 57 differences, each the old definition
  wrong (an `unset()`, `??=`, `global`/`static`/`=&` bindings, a write through an undefined variable) or imprecise, or a
  by-reference place the scope tier resolves; throw expressions 0.
- Dead arms and loops that run (the scope tier fed by every node): phpstan-spaghetti's loop overwrite fixtures become
  exact; a `$x ?? throw` whose left side PHPStan knows non-null leaves the throw's stopping point with no reaching write
  (proved unreachable). phpstan-nette's fixtures hold 56 native decisions, none between two statements asked.

## Scope pass cost

On the generated application with phpstan-nette's template value typer on the core's scope pass: 60 passes feeding
5,024 nodes, the same walks the typer ran itself; findings byte-identical, wall time the same; a warm run walks nothing
(`WarmRunCostSpawnTest` pins the `computing()` counts). Repeat: `ScopePass::passes()`/`fed()` at shutdown.

## Listed side effects

PHPStan's `getSideEffects()` as call defaults, differential over the core's suite, phpstan-spaghetti's `tests/Unit`,
phpstan-nette's forms and component suites, and the generated application:

| | core | phpstan-spaghetti | phpstan-nette |
|---|---|---|---|
| call sites fed | 41 | 378 | 0 |
| call effects changed | 8 | 49 | 0 |
| — `pure()`-like (only objectless effects) | 4 | 33 (`rand`, `getenv`, `DateTime::createFromFormat`) | 0 |
| — receiver never modified | 1 | 0 | 0 |
| — arguments only (unknown code still runs) | 3 | 16 (`preg_match`, `parse_str`, `array_push`, …) | 0 |
| object events POSSIBLE → NEVER | 4 (the new fixture) | 0 | 0 |
| test outcomes changed | none | none | none |

Outside the new fixture the changed calls are handed no object, so no object answer moves; the generated application's
outputs are identical. In a closed project (`ScopeFeedClosedProjectTest`) a method of a project class extending a
built-in one is refined where no subclass overrides it (`DateTime::add()` on `Moment extends DateTime`: never modified),
an overriding subclass keeps it possible; the benchmark application's findings are identical in all four combinations
of `projectType` and `countTestDoubles`.

## Flow rules of the facts

Differential over the core's `tests/Unit/Facts`, `SoundnessTest`, `ComposerTest`, both dependents' `tests/Unit` and
`ControlFlowDifferentialTest::compare()` (300 bodies, seed 20261130).

- **A thrown class is exact**: of 39 routes in the core's tests, 2 changed (an exact `RuntimeException` no longer reaches
  `catch (UnexpectedValueException)`; stated `orSubclass()` it does); the composer decided by exact classes already (99
  decisions in phpstan-nette unchanged). Dependents: phpstan-nette's two `throwsAt()` return a list.
- **Only a position that may throw leads into the catches**: effects in a block with a throw edge 271 → 254 (core
  fixtures), 416 → 333 (phpstan-spaghetti), 201 → 197 (phpstan-nette); 21 core assertions narrowed, none unsound; of
  6,098 generated answers 156 changed, all narrowing; 0 unsound before and after.
- **A never call exits or throws any class**: one scope-tier record changed (caught NEVER → POSSIBLE), phpstan-nette's
  23 composer ends with a path leave by an exit too; no test outcome changed.

## The composer's catches

Entering a catch from the positions of its try: phpstan-nette's 1,009 catch runs became 994, entered by one path each
(before 667 by one, 321 by two, 21 by three: the extra paths differed only by a stale `\0thrown`); no answer of its tests
moved. phpstan-spaghetti composes no try. In the core `Fixtures/Soundness/CatchEntries.php`
(`SoundnessTest::testACatchIsEnteredFromThePositionsOfItsTryThatMayThrow`) each changed answer is a state the runtime
reaches that the old model missed (the state after a later call, the `finally` and outer catch after a position's
throw) or one it cannot reach that the old model gave (a catch after `catch (Throwable)`, a try nothing in which throws).

A callee's positions throwing to the caller's try: phpstan-nette's bodies entered 28,171 → 29,890 (+6 %), paths at a
leaf 112,483 → 122,669 (+9 %), paths entering a catch 752 → 755; suite time unchanged; no expectation moved.
`CatchEntries::aCalleesPositions` is entered by 6 paths (was 4), past the callee's own `try … finally` by 11 (was 5).

The catch variable bound: over phpstan-nette's `tests/Unit` the composer enters 1,101 catch paths, 1,094 with a
variable, which held nothing traced on 1,009 and `@unknown` on 85; no answer moved.

## Branch outcomes

`Fixtures/Soundness/BranchOutcomes.php` traced by the toy domain `TracedValueHooks` (marks a condition naming `known()`
with its outcome, refuses the other outcome of one it holds for certain): bodies entered unchanged; each change is an arm
no longer entered on the outcome its condition rules out (an early-return guard's impossible arm, a ternary's,
`&&`'s, a `while` body's) or an outcome handed over; a false `&&` joined at the branch's end keeps the impossible arm
possible unless a `PartitionedMarkState` keeps the two ways apart. phpstan-nette's attachment and component-tree domains
implement `ConditionOutcomes`.

## Loop conditions

Per loop the composer runs (`Composer::loop()`): phpstan-nette 3,926 loops, 1,998 run ends, all still leaving (no domain
holds a loop condition for certain), 54 bodies entered by the steps (net +7 after memoisation); no expectation moved.
In the core's fixtures 3 of 9 run ends no longer leave (`while (true)`, `for (;;)`, a condition held for good) and a
`do` loop's impossible arm is gone (`SoundnessTest::testALoopConditionIsEvaluatedAgainAfterEachRun`).

## Order within a statement

phpstan-nette: about one leaf build in a thousand splits (17 distinct statements), 12 nested `throw`s, 365 paths at
assignment positions; bodies entered and paths at a leaf unchanged, two more paths enter catches; no expectation moved.
In the core (`StatementOrder`, `BailOuts`) every change is correct: a stated clone throws only once an earlier call
ran, an untaken arm no longer ends the path, an include that throws stops the call after it, a later operand sees an
earlier assignment, a nested `throw` or `exit` leaves.

Adopting `VariableEffects::ofStatements()` and `declarationsAt()` in phpstan-nette (its read point's and typer's
`{main}` shared, the typer completing scripts' top levels) passes its suite and walks fewer paths (bodies entered
29,890 → 28,671).

## Presence tests

phpstan-nette: expression branches 1,026 → 1,296, paths at them +15 %, `assume()` calls +6.5 %, `offsetExists()` runs on
traced objects 83 → 133; bodies entered and paths at the leaves unchanged; no expectation moved. In the core
(`PresenceTests`) every change is correct: reads only where the test may hold, the property twins call `__isset()`
and `__unset()` instead of `__get()`, `??=` writes the element.

## Per-position hooks

New API only: both dependents' full suites pass unchanged. With phpstan-nette's attachment and Latte domains implementing
the hook (a patch, not applied) every moved fixture row answers as the separate statements do
(`$this->seen($i = new TextInput(), $i->getForm())`: certain instead of possibly another component; a template variable
assigned before a render in the same statement is in its context). A first draft reading the nested render at the
split leaf's end put a variable assigned after the render into its context: the render is read at `called()`.

## Abstract methods

`Compose\ImplementationsTest` with `TracedValueHooks`: `Shape::run()` calling an abstract `draw()` with three
implementations marks each (possible) and enters 5 bodies (was 1); an interface-typed receiver with two
implementations joins them (was one opaque call); past the cap of 16, in an open project and for a concrete overridden
method nothing changes. Opt-in: no dependent's answer moves.

## Strong updates

`Fixtures/Soundness/Fields.php` with `TracedValueHooks`: two stores into one object answer the later value (was both),
so do two names for one object, `$this`'s fields across methods, traits and a closure that runs, and a certain
reference; escaped objects, two objects, loops creating objects, clones, `__set()`, hooks, static properties keep the
union. phpstan-nette's full suite: one expectation moved, to the correct answer (a certain reference means the attached child, no
finding); the benchmark application's findings unchanged; phpstan-spaghetti unchanged. Answering `ValueId::UNKNOWN` for
reads of escaped objects' fields moved 9 phpstan-nette expectations to less precise form shapes and was dropped; a loop
fixpoint replacing the entry heap never ended where a run moves values between fields (28 spawned analyses timed out),
so the entry heap is joined.
