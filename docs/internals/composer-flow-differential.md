Maintainer documentation; the user-facing guide is ../../README.md.

# The composer's catches, branch outcomes, loop conditions, abstract methods and fields: what they change

Changes of the composer, each measured against the code before it, as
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


## 4. An abstract method joins its implementations

Commit "Join the implementations of an abstract method a call dispatches to in a closed project" against `861e6e7`
([general-semantics.md](general-semantics.md#an-abstract-method-joins-its-implementations-2026-12-12)). Before is the
composer without a `Finality` (as before the commit, and as every composer a dependent constructs today); after is
`followImplementations()` with the closed project of the fixtures (`Compose\ImplementationsTest`, toy domain
`TracedValueHooks`):

| Fixture | before: marks; bodies entered | after: marks; bodies entered |
|---|---|---|
| `Shape::run()` (`$this->draw()`, three implementations) | `end, start`; 1 | `circle (maybe), circleDetail (maybe), end, square (maybe), start, triangle (maybe)`; 5 |
| the same, `Triangle.php` excluded from the scanned set | `end, start`; 1 | the same without `triangle`; 4 |
| `Single::run()` (one implementation) | ``; 1 | `only`; 2 |
| `Doubled::run()`, `createMock(Doubled::class)` in test code, doubles counted / not | ``; 1 | `only (maybe)` / `only`; 2 |
| `Studio::work()` (`$this->painter->paint(new Traced())`, `Painter` an interface, two implementations) | `opaque:unreadable:…Painter::paint():T` | `brush:T (maybe), roller:T (maybe)` |
| `Many::run()` (17 implementations, past the cap) | ``; 1 | unchanged |
| `Shape::described()` (`$this->describe()`, a concrete method `Square` overrides) | `shapeDescribe`; 2 | unchanged |
| any of them in an open project | — | unchanged |

Every change is a state the runtime reaches that the old model did not give (an implementation's effects), or a call
no longer handed to unknown code where the closed project lists every object it can run on.

**What the dependents change.** Nothing: the join is opt-in (`Composer::followImplementations()`), no dependent calls
it, no signature they use changed; both dependents' `tests/Unit` and `tests/Integration` pass unchanged over the commit
(run with section 5's). Merging only the core breaks nothing. phpstan-nette adopts it by calling
`followImplementations()` where it constructs a composer with a `Finality` (its `HierarchyOverrides` has one) and
recording `getValueDependencies()` beside `getReadFiles()`; its `HierarchyOverrides::mayOverride()` answers true for
every abstract first-party method, which the composer no longer asks once the join is complete.

## 5. Strong updates and `$this`'s fields

Commit "Replace a field one known object holds and keep the traced object's fields" against the commit of section 4
([general-semantics.md](general-semantics.md#step-8-strong-updates-and-thiss-fields-2026-12-12)). Toy domain
`TracedValueHooks`, fixtures `Fixtures/Soundness/Fields.php` (`AbstractFields`, `HookedFields`, `References`); marks
`name:ids`, bodies entered where counted (unchanged where not given).

| Fixture | before | after | judged |
|---|---|---|---|
| `replacedOnOneObject` (`$box->value = A; $box->value = B`) | `A,B` | `B` | now correct |
| `twoNamesForOneObject` (`$b = $a`, store through each) | `A,B` | `B` | now correct |
| `thisReplaced`, `anotherNameForThis` (`$self = $this`) | `` | `B` | now correct (B6) |
| `writtenInOneMethodReadInAnother` (`init()` then `render()`) | `` | `A` | now correct (B6) |
| `writtenByATraitMethod`, `writtenByAClosureThatRuns` | `` | `B` | now correct (B6) |
| `writtenOnOneBranch` | `` | `A,B` | more precise (B6), the join keeps both |
| `aCertainReference` (`$a = &$b; $b = A; $b = B`) | `A,B` | `B` | now correct (B3) |
| `References::alias` (`$value = null` after `$alias = &$value`) | `alias:T` | `alias:` | now correct (B3) |
| `thisWrittenByAnUnreadMethod`, `abstractHookMayWrite` (A, unread call, B) | `` | `A,B` | more precise, not replaced after the escape |
| `writtenByAnUnreadCallee` (`attach($box)`, then B) | `later:A,B` | `later:A,B` | unchanged: escaped, the store adds |
| `writtenByAClosureThatMayRun` (`array_map()`) | `` | `A,B` | more precise (B6), the arm may not run |
| `aReferenceToTheProperty`, `storedWhereTheTraceKeepsNothing` | `A,B` | `A,B` | unchanged: escaped |
| `mayBeEitherObject`, `aLoopWritesEachObject` | `A,B` | `A,B` | unchanged: two objects; 7 → 8 bodies (each loop) |
| `aLoopCreatesManyObjects` | `A,B` | `A,B` | unchanged: `many`; 7 → 10 bodies |
| `aLoopSwapsTwoFields` | — | both `A,B`; 3 bodies | ends (the entry heap is joined, section rule) |
| `aCloneIsAnotherObject`, `aMagicSetter`, `aHookedProperty`, `unsetKeepsWhatItHeld`, `aStaticProperty`, `readBeforeAnyWrite`, `aPossibleReference` | — | unchanged | weak by design |
| `aReferenceInALoop` | `A,B`; 5 | `A,B`; 6 | unchanged answer, one more run |
| `LoopConditions::conditionAfterEachRun` | 4 bodies | 4 bodies | unchanged (marks only for traced allocations) |

**What the dependents change.** Both dependents' full suites (`tests/Unit` and `tests/Integration`) were run over
scratch copies of their `v1.x` (phpstan-nette 37f77689, phpstan-spaghetti cb6efb9) with the core's `src` overlaid,
before (section 4's commit: nette 4,240 tests, 786 skipped, green; spaghetti 2,089, green) and after:
- phpstan-spaghetti: unchanged (it does not use the composer).
- phpstan-nette: one expectation moves, `tests/Unit/Component/UnattachedParentAccessTracingRuleTest.php:94`,
  fixture `tests/Doubles/Component/Tracing/UnattachedParentAccessTracingFixture.php:126`
  (`aReferenceMayReplaceIt()`: `$alias = &$input; $alias = $this->other(); $input->getForm()`): "getForm() may throw
  … handed to or reachable by code the analysis does not read; the receiver may be another component" → no finding.
  Now correct: the reference is certain, `$input` is the attached child `other()` returns. Merging only the core fails
  that one assertion; the patch deletes it.
- phpstan-nette-benchmark `make check-findings` (nette + core): the findings match `expected/` before and after.

A first version also answered `ValueId::UNKNOWN` for every read of an escaped object's field: 9 more phpstan-nette
expectations moved (form shapes opened with `unfollowed_call` in `ComponentDumpTypeTest`, `InferenceTypeInferenceTest`,
`InferenceIntegrationSnapshotTest`, `InferenceComponentPathRuleTest`, `MatrixAssertTest`, `ReadTypeAgreementSpawnTest`,
`CertainMissingComponentGuardTest`), all less precise where the forms domain models the calls, so it was dropped
(general-semantics.md, "Escape"). A first loop fixpoint that replaced the entry heap with the runs' heap never ended
where a run moves values between fields (28 phpstan-nette spawned analyses timed out); the entry heap is joined now.
