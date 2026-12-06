Maintainer documentation; the user-facing guide is ../../README.md.

# The composer's catches and branch outcomes: what they change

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
