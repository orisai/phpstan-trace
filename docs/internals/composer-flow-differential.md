Maintainer documentation; the user-facing guide is ../../README.md.

# The composer's catches, branch outcomes and loop conditions: what they change

Two changes of the composer, each measured against the code before it, as
[side-effects-differential.md](side-effects-differential.md) measured the side effects: the `src` of both commits
copied to a scratch directory, instrumented to log every decision the change touches, and run over
- the core's `tests/Unit` (the fixtures of the new tests traced by both, so a record of a new fixture shows what it
  answered before);
- phpstan-spaghetti `tests/Unit` (2,031 tests) and phpstan-nette `tests/Unit` (3,244 tests, 598 skipped by the
  runtime's versions) at their committed HEADs (0b86098, 51925ca6) with the core's `src` and `extension.neon` overlaid.

## 1. The composer enters a catch from the positions of its try

Commit `974f40e` against `b88c01a`
([general-semantics.md](general-semantics.md#the-composer-enters-a-catch-from-the-positions-of-its-try-2026-12-06)).
Logged: for each catch the composer runs, the paths entering it (`Composer::tryNode()`, after the join).

| | core | phpstan-spaghetti | phpstan-nette |
|---|---|---|---|
| catches run | the fixtures below | 0 → 0 | 1,009 → 994 |
| paths entering them | the fixtures below | — | 1,372 → 994 |
| — catches entered by 1 / 2 / 3 paths | — | — | 667 / 321 / 21 → 994 / 0 / 0 |
| — catches entered by no path | — | — | 0 → 0 |
| test outcomes changed | the one assertion below | none | none |

- **phpstan-nette.** The catches it runs are in vendor and fixture bodies its traces enter: Kdyby Replicator's
  `Container::__construct()` (`try { $this->factoryCallback = Closure::fromCallable($factory); } catch
  (InvalidArgumentException $e) { … }`, 347 → 332 runs, the forms and component-tree domains), PHPUnit's mock
  generator, nette/component-model's `Component::notify()` and `setParent()`, presenters of the Latte fixtures, and
  the forms fixtures `CaughtReads`, `GuardedValueReads`, `FormCloneCaughtOutsideMethods`. Every catch entered by two or
  three paths before was entered by paths differing only by a stale `\0thrown` (`Nette\InvalidStateException`, left
  on paths running on from a handler that threw; logged with the paths' keys: 325 of the Replicator's 347): the same
  path twice. Now its throw no longer leaks, so each catch is entered by one path, and 15 traces whose paths joined
  before the constructor ran it once instead of twice. No answer of its tests moves: these catches see the state after
  the try's one call or field store, which the paths entering the try already covered for the domains' answers.
- **phpstan-spaghetti** composes no try (its traces of file-level scripts walk no `try` through the composer).
- **The core.** `SoundnessTest`'s `ScopeReach::clonedThrowsExactlyPastANarrowerCatch()` was the one assertion that
  moved: `$thrown = new Traced()` inside the try is now seen by `catch (DomainException)` (the `new` and the
  statement after it are positions; the facts answer so too), so the exactness it pins was no longer visible; the
  fixture (and its or-subclass twin) creates both objects before the try and asserts `caughtLogic:T` alone (the stated
  clone is the try's only position; before: `caughtDomain: (maybe), caughtLogic:T (maybe)`). The new fixture
  `CatchEntries` traced by both (`SoundnessTest::testACatchIsEnteredFromThePositionsOfItsTryThatMayThrow`, the marks of
  each way out; bodies entered with the plain domain / a partitioned one):

| method | before | after | bodies entered before → after (plain; partitioned) |
|---|---|---|---|
| `afterEachCall` | throw: `caught` | throw: `caught, first (maybe), second (maybe)` | 3 → 3; 3 → 3 |
| `afterAQuietStatement` | throw: `caught:T` | throw: `caught:, first (maybe)` | 2 → 2; 2 → 2 |
| `nothingThrows` | next: `caught (maybe)` | next: `` | 1 → 1; 1 → 1 |
| `aThrowableCatchTakesEveryPosition` | next: `exception (maybe), first (maybe), throwable (maybe)` | next: `first (maybe), throwable (maybe)` | 2 → 2; 2 → 2 |
| `aStatedThrowAtTheTryStart` | next: `logic (maybe), runtime (maybe)` | next: `logic` | 2 → 2; 2 → 2 |
| `nestedTries` | throw: `outer` | throw: `first (maybe), inner (maybe), outer, second (maybe)` | 3 → 3; 4 → 5 |
| `aPositionOfACatchThrowsThroughTheFinally` | throw: `outer` | throw: `finally (maybe), first (maybe), outer, second (maybe)` | 3 → 3; 3 → 4 |
| `aFinallyReturningSwallowsAPositionsThrow` | next: `finally, first, second` | next: `finally, first (maybe), second (maybe)` | 3 → 3; 3 → 3 |
| `aFinallyAloneLetsAPositionsThrowGo` | next: `finally, first` | unchanged | 2 → 2; 2 → 2 |
| `aLoopBreakingThroughAFinally` | throw: `caught` | throw: `caught, finally (maybe), first (maybe), second (maybe)` | 3 → 3; 5 → 5 |
| `manyPositions` (8 calls, the catch calls `handled()`) | next: `first (maybe), handled (maybe), second (maybe)` | unchanged | 10 → 10; 10 → 12 |
| `fewPartitions` (3 marks) | — | — | 2 → 2; 2 → 5 |
| `manyPartitions` (12 marks) | — | — | 2 → 2; 2 → 7 |

  (A row's other ways out are unchanged. `handled()` is entered once per path entering the catch: with the
  partitioned domain three paths for `manyPositions` (no mark, `first`, both), four for three marks, six for twelve:
  thirteen partitions joined past `Flow::MAX_PARTITIONS`.) Every change is a state the runtime can reach that the old
  model missed (the catch after a later call, the `finally` and the outer catch after a position's throw, the return of
  a `finally` swallowing it) or a state it cannot reach that the old model gave (a catch after a `catch (Throwable)`,
  a catch of a try nothing in which throws, a catch of another class than the stated clone's, the object a quiet
  statement overwrote).

**What the dependents change.** Nothing: no interface changed, and both `tests/Unit` pass unchanged over the commit.

## 2. The outcome a branch is entered on

Measured the same way, the "before" being the composer with the hook never asked (what v1.x gives, the
`SummaryBuilder` changes only adding the conditions to `Arm` and `Loop`): the new fixtures
(`Fixtures/Soundness/BranchOutcomes.php`) traced by `TracedValueHooks`, which marks a condition naming `known()` or
`->known` with its outcome and refuses the other outcome of one the path holds for certain. Bodies entered are
unchanged on every fixture (1, or 2 where a helper is called; the same with `PartitionedMarkState`): the hook refines
the paths, it enters nothing new. The answers:

| Fixture | Before | After |
|---|---|---|
| `thenAndElse` | throw: —; next: `after` | throw: `known('a')=true`; next: `after, known('a')=false` |
| `elseifAfterAFalseCondition` | throw: — | throw: `known('a')=false, known('b')=true` |
| `earlyReturnGuard` | next: `guarded (maybe), impossible (maybe)` | next: `guarded (maybe), …` (no `impossible`) |
| `bothOperandsOfATrueConjunction` (partitioned) | throw: — | throw: `known('a')=true, known('b')=true` |
| `eitherOperandOfAFalseConjunction` | `impossible (maybe)` | plain: `impossible (maybe)` (the two ways joined at the branch's end); partitioned: no `impossible` |
| `bothOperandsOfAFalseDisjunction` (partitioned) | throw: — | throw: `known('a')=false, known('b')=false` |
| `comparedWithABool` | next: `notExactlyTrue` | next: `known('a') === true=false, notExactlyTrue` (no outcome of the operand) |
| `ternaryArms`, `rightOperandOfAnd`, `rightOperandOfOr` | `impossible (maybe), ran (maybe)` | `ran (maybe)` (no `impossible`) |
| `rightOperandOfCoalesce` | `ran (maybe)` | `isset(known('a'))=… (maybe), ran (maybe)` |
| `whileLoop` | `afterLoop (maybe), body (maybe), impossible (maybe)` | no `impossible`; `afterLoop` stays possible (after a run nothing is assumed) |
| `whileLoopLeftByABreak` | `afterBreak (maybe)` | unchanged (a break assumes nothing) |
| `asserted` | `impossible (maybe)` | `known('a')=true` |
| `sideEffects` (`if ($value = known('a'))`) | — | the assignment whole on each outcome |
| `issetOfTwo` | — | throw: `isset($this->known['a'])=true, isset($this->known['b'])=true` |
| `tooManyAlternatives` (nine `||`) | — | throw: the whole disjunction true (past `MAX_SPLIT`); next: each alternative false |
| `matchTrue` | `impossible (maybe), ran (maybe)` | `ran (maybe)`, the arm on `true === known('a')` |

(— : no mark; the ways out of every fixture are the same before and after, no path is dropped where the toy domain
holds no contradiction.) Every change is a state the runtime cannot reach that the old model gave (an arm entered on
the outcome its condition rules out) or a fact the runtime establishes that the old model did not hand over.

**What the dependents change.** Nothing: neither implements `ConditionOutcomes`, so the composer never builds
`AssumedOutcomes` for them; the new `Arm` and `Loop` parameters default to nothing and no dependent constructs either
(phpstan-nette uses `Ir\Leaf` only for its statement). Both `tests/Unit` pass unchanged over the commit (2,031; 3,244
with 598 skipped). Merging only the core breaks nothing; phpstan-nette's clone guards stay unproven until it
implements the hook ([general-semantics.md](general-semantics.md#the-outcome-a-branch-is-entered-on-2026-12-06)
holds the intended code).

## 3. A loop's condition after each run

Commit "Evaluate a loop's condition again after each run" against `671b76e`
([general-semantics.md](general-semantics.md#a-loops-condition-after-each-run-2026-12-11)). Logged per loop the
composer runs (`Composer::loop()`): the paths ending a run, those leaving by the condition, those left after
`ConditionOutcomes`, the bodies the step enters; and every body entry. The dependents at `05c8f21b` (phpstan-nette,
3,268 tests, 598 skipped) and `cb6efb9` (phpstan-spaghetti, 2,033 tests), the core's `src` linked in.

| | core | phpstan-spaghetti | phpstan-nette |
|---|---|---|---|
| loops run (`foreach` / `while`, `for` / `do`) | 18 (8 / 7 / 3) | 0 (it runs no composer) | 3,926 (1,971 / 1,872 / 83) |
| paths ending a run of a `while`, `for` or `do` loop | 9 | — | 1,998 |
| of them leaving the loop (before: all) | 6 | — | 1,998 |
| loops whose step holds a call | 7 | — | 1,799 |
| bodies the steps entered | — | — | 54 |
| bodies entered in total | — | — | 29,902 → 29,909 |

No expectation of either dependent moves: phpstan-nette's loops are its models' `while (maybe())` and fixture loops
whose condition no domain decides or refines (none of its domains holds a loop's condition for certain), so every path
ending a run still leaves; the change adds the condition's calls on the way out (54 body entries, net +7 after the
fixpoint's memoisation). The core's own fixtures show what it does where a domain knows more (section 2's toy domain):
3 of the 9 run ends no longer leave (`while (true)`, `for (;;)`, `known('a')` held for good) and 1 more is left on
the condition false (the `do` loop's `impossible` arm gone).

**What breaks if only the core is merged.** Nothing: both `tests/Unit` pass unchanged; no dependent constructs
`Ir\Loop` or reads it (phpstan-nette reads `Ir\Leaf`, `CallSite`, `CallableCreation` and `MethodSummary::getLeaves()`,
which lists a `do` loop's condition once, as before).

