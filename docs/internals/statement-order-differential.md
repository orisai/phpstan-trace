Maintainer documentation; the user-facing guide is ../../README.md.

# The order within a statement, the scope pass's leftovers, a callee's positions: what they change

Three changes (and a fourth and fifth in sections 4 and 5), each measured against the code before it, as [composer-flow-differential.md](composer-flow-differential.md)
measured the catches: the `src` of `fda5c86` (before), of `a782c50` (the order within a statement) and of the final
commit copied to a scratch directory, instrumented to count the decisions the changes touch, and run over
- the core's `tests/Unit` fixtures of the new tests, traced by all three (`TracesFixtures::traceCounting()`, with the
  plain mark domain and with `PartitionedMarkState`);
- phpstan-spaghetti `tests/Unit` (2,033 tests) and phpstan-nette `tests/Unit` (3,265 tests, 598 skipped by the
  runtime's versions) at their v1.x HEADs (cb6efb9, b9e3618e) with the core's `src` and `extension.neon` overlaid.

Counts are of the whole suite run (8 workers; a body's summary is built once per worker, so build counts vary by a few
with the split of the tests). No test asserts a time.

## 1. The order within a statement

Commit `a782c50` ([general-semantics.md](general-semantics.md#the-order-of-effects-within-a-statement-2026-12-11)).

| | phpstan-spaghetti | phpstan-nette |
|---|---|---|
| leaves built | 122 → 122 | 25,592 → 25,591 |
| leaves split (builds / distinct statements) | 0 / 0 | 26 / 17 |
| `throw` nested in an expression, built | 0 | 12 |
| paths at an operation (clone or include) | 0 | 12 |
| paths at an assignment position | 0 | 365 |
| bodies entered (paths) | 0 → 0 | 28,171 → 28,171 |
| paths at a leaf | 0 → 0 | 112,483 → 112,483 |
| paths entering a catch | 0 → 0 | 750 → 752 |
| test outcomes changed | none | none |

- **phpstan-nette.** About one leaf build in a thousand splits: 17 distinct statements of the bodies its tests trace
  hold an assignment, clone or include followed by another position or inside an arm. The paths the composer walks are
  unchanged; two more paths enter catches (an assignment that may throw is now a position of its own inside a try). No
  expectation of its tests moves. One assertion count grows by two (`LatteAnalysisCacheTest::testEverySourceOfEveryCacheProducingPackageSaltsTheCodeVersion`
  salts every core source; `Ir/Operation.php` and `Ir/Assignment.php` are new), not an expectation.
- **phpstan-spaghetti** composes no body (its traces are of the facts); its summaries build the same leaves, none split.
- **The core.** The fixture `StatementOrder` and `BailOuts`' nested throw and exit, before → after (the trace's ways
  out; bodies entered with the plain domain):

| method | before | after | bodies |
|---|---|---|---|
| `aCloneBeforeALaterCall` (`[clone $o, $this->first()]`) | throw: `first` | next: `after, first` | 3 → 3 |
| `aCloneHandedToTheCall` (`$this->firstOf(clone $o)`) | throw: `first` | next: `after, first` | 3 → 3 |
| `aCloneAfterAnEarlierCall` (`[$this->first(), clone $o]`) | throw: `first` | unchanged | 3 → 3 |
| `aCloneInAnArmNotTaken` | throw: `` | throw: ``, next: `after` | 2 → 2 |
| `anIncludeBeforeALaterCall` | throw: `first` | throw: `` | 2 → 1 |
| `anAssignmentSeenByALaterOperand` (`$this->seen($a = new T(), $a)`) | next: `seen:` | next: `seen:T` | 3 → 3 |
| `anAssignmentInTheTakenArmOnly` | next: `seen:` | next: `seen:T` | 3 → 3 |
| `aThrowInsideAnExpression` (`$x ?: throw …`) | next: `after` | throw: ``, next: `after` | 2 → 2 |
| `anExitInsideAnExpression` | next: `after` | exit: ``, next: `after` | 1 → 1 |
| `BailOuts::nestedThrow` | next: `afterThrow` | throw: ``, next: `afterThrow` | 1 → 1 |
| `BailOuts::nestedExit` | next: `afterExit` | exit: ``, next: `afterExit` | 1 → 1 |

  Every change is now correct: the stated clone throws only once `first()` ran, which PHP runs after the clone (the
  first two rows), not before; an arm a path does not take no longer ends it; an include that throws stops the call
  after it (`first()` is no longer entered); a later operand sees the assignment of an earlier one; a nested `throw` or
  `exit` leaves. None is a regression.

## 2. The scope pass's leftovers

Commit `daa5754` ([general-semantics.md](general-semantics.md#the-scope-passs-leftovers-trait-contexts-a-files-top-level-the-body-holding-a-position-2026-12-11)).
New API only; the joined tier, `VariableEffects::of()` and `completeFile()` answer as before, so both dependents' suites
pass unchanged over it (the counts of section 3 include it). Adopting it, both suites pass too, with these patches
(not applied):

- **phpstan-spaghetti** (`src/Seam/Effects/FileFlow.php`, `src/Seam/Effects/FileVariables.php`): build the top level's
  facts with `VariableEffects::ofStatements($stmts, $phpVersionId)` instead of a `{main}` function of their own (and
  drop the `Identifier` import). The flow and the variables build their facts over different lists (the flow leaves
  out the end marker), so they still hold two sets; the gain is one set per list across the walks of one parse.
- **phpstan-nette**:
  - `Forms\Rule\Effects\Bodies::ofStatements()` filters the statements and returns `VariableEffects::ofStatements()`
    (its own attribute, the `{main}` function and the list memo go); `Effects\ScopedBodies::complete()` names
    `VariableEffects::STATEMENTS_NAME`;
  - `Latte\Bridge\Tracing\ScopeValueTyper::locate()` walks `VariableEffects::ofStatements($ast)->declarationsAt($start,
    $end)` (the innermost method, else the innermost function, else the script) instead of two `NodeFinder` searches;
  - `ScopeValueTyper::compute()` stages a script's walk with `ScopePass::stage(VariableEffects::ofStatements($ast),
    …)` as it stages a method's, so a kept pass completes the script's top level, which the read point then shares
    (it was observed only).

  With the patch the suite passes unchanged (3,265 tests); the trace walks fewer paths (bodies entered 29,890 →
  28,671, paths at a leaf 122,669 → 118,639, not broken down by body; the scripts' top levels the typer now completes
  are the change it makes to what the composer reads).
- **Trait methods per using class** need more than a patch: the read point asks `Selection::byReferenceWrites()` of
  `isComplete('')`, which a trait method never is, and does not carry the class the read is in down to it; threading
  `$scope->getClassReflection()` through `ReadPoint::addedBefore()` to `Selection` and asking `inContext($class)` there
  (`ScopedBodies::complete()` staging `ofBody($file, $node, $trait, $class)` with `$class` as the context) answers a
  trait method's read in the class it is read in instead of at the syntax tier.

## 3. The positions of a body entered inside a try

Commit `f33066f` ([general-semantics.md](general-semantics.md#the-positions-of-a-body-entered-inside-a-try-2026-12-11)).

| | phpstan-spaghetti | phpstan-nette |
|---|---|---|
| bodies entered (paths) | 0 → 0 | 28,171 → 29,890 |
| paths at a leaf | 0 → 0 | 112,483 → 122,669 |
| paths entering a catch | 0 → 0 | 752 → 755 |
| catches run | 0 → 0 | 685 → 685 |
| test outcomes changed | none | none |
| suite time (one run each, 8 workers) | 6.8 s → 6.9 s | 39.3 s → 36.9 s |

- **phpstan-nette.** About 6 % more bodies and 9 % more leaf paths: the positions of bodies entered from a try now
  throw to it, and those paths run the `finally` blocks between them and the catch, entering what those blocks call
  (not broken down by body). Three more paths enter a catch after the join per partition. No
  expectation moves: the catches its domains read see the state after the try's one call, which already covered the
  answers.
- **The core** (`CatchEntries`, bodies entered with the partitioned domain): `aCalleesPositions` 4 → 6 (the catch
  entered before the call and after each of the callee's three marks, was before and after the call);
  `aCalleesPositionsPastItsOwnTry` 5 → 11 (each mark with and without the callee's `finally`, whose own call may
  throw); `aCalleesPositionsWithNoTryOpen` 4 → 4. The marks joined at the end are unchanged. Now correct: a catch sees
  the half-way states of the body it called.

## 4. The protocol of a presence test

The change of [general-semantics.md](general-semantics.md#the-protocol-of-a-presence-test-2026-12-11), measured the
same way: the `src` of `2256fca` (before) and of the branch, instrumented alike, both dependents' `tests/Unit` at the
same HEADs (cb6efb9, b9e3618e), run from scratch copies with the core in `vendor/orisai/phpstan-trace`, caches cleared
before each run, 8 workers.

| | phpstan-spaghetti | phpstan-nette |
|---|---|---|
| leaves built | 122 → 122 | 29,205 → 29,273 (worker split; 29,245 on another run before) |
| leaves split (builds / distinct statements) | 0 / 0 → 0 / 0 | 26 / 15 → 26 / 15 |
| expression branches built | 2 → 2 | 1,026 → 1,296 |
| paths at an expression branch | 0 → 0 | 11,124 → 12,756 |
| `assume()` calls / paths refused | 0 → 0 | 11,846 / 15 → 12,616 / 15 |
| paths at an `offsetExists()` / runs of it on a traced object | 0 → 0 | 930 / 83 → 1,972 / 133 |
| paths at an `offsetGet()` / runs | 0 → 0 | 6,028 / 2,077 → 6,028 / 2,077 |
| bodies entered (paths) | 0 → 0 | 29,882 → 29,882 |
| paths at a leaf | 0 → 0 | 122,651 → 122,651 |
| test outcomes changed | none | none |
| suite time (one run each) | 9.1 s → 8.2 s | 44.2 s → 44.6 s |

- **phpstan-nette.** A quarter more expression branches are built (the tests of the containers isset(), empty() and
  `??` reach through; a plain array or a declared property pays one such branch per level), the paths at them grow by
  15 % and the hook is asked 6.5 % more often, but no path survives them that did not before: the paths at the leaves
  and the bodies entered are the same, no leaf is split by them. Fifty more `offsetExists()` runs on traced containers
  (the tests before the reads of `$this['x'] ?? …` and `empty()`), answered by its domain's own modelling. No
  expectation moves; its `ComponentTreeModel::assumed()` already reads `isset($c['x'])` and `$c->offsetExists('x')`, so
  the true arm holds the child present where it did after the old `isset()` arm of `??`, and the false arm absent.
- **phpstan-spaghetti** composes no body; its summaries build the same leaves and branches.
- **The core** (`PresenceTests`, `TracedValueHooks`, bodies entered with the plain domain), before → after:

| method | before | after | bodies |
|---|---|---|---|
| `emptyOfAnElement` | `offsetGet:T` | `offsetExists:T, offsetGet:T (maybe)` | 3 → 4 |
| `coalescedElement` | `fell (maybe), offsetGet:T` | `fell (maybe), offsetExists:T, offsetGet:T (maybe)` | 4 → 5 |
| `coalesceAssignedElement` | `offsetGet:T` | `offsetExists:T, offsetGet:T (maybe), offsetSet:T (maybe)` | 3 → 5 |
| `issetOfAProperty` | `get:T` | `isset:T` | 3 → 3 |
| `emptyOfAProperty` | `get:T` | `get:T (maybe), isset:T` | 3 → 4 |
| `coalescedProperty` | `fell (maybe), get:T` | `fell (maybe), get:T (maybe), isset:T` | 4 → 5 |
| `unsetProperty` | `get:T` | `unset:T` | 3 → 3 |
| `issetOfTwo` | `get:T, offsetExists:T` | `isset:T (maybe), offsetExists:T` | 4 → 4 |
| `coalescedAfterASetTest` (next) | `isset=true, offsetExists, offsetGet` | the same, `fell (maybe)` with `$known['a'] === null=true` | 4 → 6 |
| `coalescedAfterAnUnsetTest` (next) | `fell, isset=false, offsetExists, offsetGet:T` | `fell, isset=false, offsetExists:T` | 5 → 5 |
| `issetOfAnElement` | `offsetExists:T` | unchanged | 3 → 3 |
| `BailOuts::magicProperties` | `get, …, set` | `get, isset, …, set` | |

  Every change is now correct: the reads run only where their test may hold (a guard holding the element unset leaves
  no read), the tests run, the property twins call `__isset()` and `__unset()` instead of `__get()`, `??=` writes
  the element, and the right operand of `??` runs where the test held but the read gave null, as PHP does. None is a
  regression.

## 5. Per-position domain hooks

The change of [general-semantics.md](general-semantics.md#per-position-domain-hooks-2026-12-11) (`8986771`): new API
only, so a domain without `PositionEffects` runs exactly as before. Both dependents' full suites (`tests/Unit` and
`tests/Integration`) at their v1.x HEADs (cb6efb9, 46e10243), run from scratch copies with the core in
`vendor/orisai/phpstan-trace`, pass over the core alone: phpstan-spaghetti 2,089 tests, phpstan-nette 4,226 (786
skipped by the runtime's versions); no expectation moves.

With phpstan-nette's attachment and Latte domains implementing the hook (a patch of about 200 lines, not applied:
`AttachmentTraceHooks` attaches by an element store and sets a local's exact object in `assigned()`, its `leaf()` and
`splitLeaf()` share the statement's end, which skips what was told; `LatteTraceHooks` reads a template variable's
assignment in `assigned()` and a render call in `called()`, and its split statement's end leaves the render calls out)
its full suite passes with the two pinning tests moved, every moved row to the answer of the separate statements:

| fixture row | before | after |
|---|---|---|
| `StatementOrderAttachment::attachedEarlierInTheStatement` (`$this->seen($this['a'] = $input, $input->getForm())`) | possibly (handed to code not read) | no finding |
| `attachedInAnEarlierArrayItem` (`[$this['b'] = $input, $input->getForm()]`) | possibly (handed to code not read) | no finding |
| `assignedEarlierInTheStatement` (`$this->seen($input = new TextInput(), $input->getForm())`) | possibly (another component) | certain |
| `attachedThroughALocalAssignedEarlierInTheStatement` | possibly (handed to code not read) | no finding |
| `StatementOrderControl::renderAssignedEarlier` | `t.latte: ` | `t.latte: early` |
| `renderAssignedLater` (`$this->seen($this->template->render(…), $this->template->late = 1)`) | `t.latte: ` | `t.latte: ; late: late` |
| `renderThroughALocal` | `t.latte: ; open: … unread call` | `t.latte: local` |
| `renderFileSetEarlier` (a nested `setFile()`, no assignment: not split) | `: ` | unchanged |

Counted over phpstan-nette's `tests/Unit` (3,279 tests) with the patch (paths, a hook asked once per path):

| domain | paths at a split leaf | paths at an assignment position | `assigned()` | `called()` |
|---|---|---|---|---|
| attachment | 6 | 7 | 7 | 12 |
| Latte | 139 | 357 | 357 | 279 |
| component tree (no hook) | 44 | 36 | – | – |
| forms shapes (no hook) | 100 | 77 | – | – |

- **The drafted patch was wrong for Latte.** With `assigned()` and `splitLeaf()` alone the Latte domain applied a
  template variable at its position but still read the statement's nested render at its end, after it:
  `renderAssignedLater` answered `t.latte: late` (the variable in the render's context, where PHP renders before
  assigning it). Reading the render where its call is made (`called()`) puts both in PHP's order.
- **phpstan-spaghetti** composes no body; nothing to move.
- **The core**: `PositionEffectsTest` (the toy domain's answers against a domain reading the assignments in `leaf()`,
  listed in the general semantics).

## What breaks if only the core is merged

Nothing in either dependent: both suites pass over the core alone, the presence protocol of section 4 included (no
dependent constructs `Ir\PropertyAccess` or reads its `isWrite()`), and the per-position hooks of section 5 (no
dependent implements `PositionEffects` or constructs `Ir\CallSite`; the full suites, `tests/Integration` included,
pass over `8986771`). phpstan-nette's `AttachmentTraceHooks` reads
`Leaf::getAssignments()` of a `new Leaf($stmt)` it builds itself, unchanged; its trace domains see the same
`TraceHooks::leaf()` calls. Its stores key on the core's code version, so a merged core invalidates them once, as any
core change does.
