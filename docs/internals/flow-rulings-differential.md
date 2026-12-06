Maintainer documentation; the user-facing guide is ../../README.md.

# The owner's flow rulings of 2026-12-06: what they change

Three rulings on the open questions of [general-semantics.md](general-semantics.md#the-catches-a-termination-reaches-by-class-2026-12-05),
each measured on its own against the code before it, as
[side-effects-differential.md](side-effects-differential.md) measured the side effects: the `src` of both commits copied
to a scratch directory, instrumented to log every decision the ruling touches, and run over
- the core's `tests/Unit/Facts`, `tests/Unit/SoundnessTest.php` and `tests/Unit/ComposerTest.php` (each commit with its
  own tests, so a record of a new fixture shows as added, not changed);
- phpstan-spaghetti `tests/Unit` (2,031 tests) and phpstan-nette `tests/Unit` (3,221 tests) at their committed HEADs
  (d6eb02f, d983d001) with the core's `src` overlaid, nette with the patch the API change needs (below);
- for the flow's precision, `ControlFlowDifferentialTest::compare()` (300 generated bodies, seed 20261130, 76,800 runs
  each, with and without the literals the scope tier decides): `imprecise` counts the answers a run does not reach
  (a possible write never observed, a possible run of a marker that never ran), `differences` the unsound ones.

## 1. A thrown class is exact unless stated with its subclasses

Commit `e5a4a13` ([general-semantics.md](general-semantics.md#a-thrown-class-is-exact-unless-stated-with-its-subclasses-2026-12-06)).
Logged: each class an operation stated with `CallEffect::throwing()` routes through the catches around it
(`VariableEffects::route()`: the classes, how surely a catch takes it, the blocks it goes to), and each catch the
composer decides for a path leaving by a throw (`Composer::catches()`: the catch's classes, the class thrown, the
answer).

| | core | phpstan-spaghetti | phpstan-nette |
|---|---|---|---|
| facts: routes logged before → after | 22 → 39 | 0 → 0 | 0 → 0 |
| — changed | 2 (one test asking twice) | — | — |
| — added by the new fixtures | 17 | — | — |
| composer: catch decisions before → after | 15 → 19 | 0 → 0 | 99 → 99 |
| — changed | 0 | — | 0 |
| — added by the new fixtures | 4 | — | — |
| test outcomes changed | the one assertion below | none | none |

- **Changed** (`TerminatingOperationTest::testAnOperationThrowingSeveralClassesReachesTheCatchesTheClassesDecide`,
  a consumer's resolver of the runtime's classes): `stop()` stated as throwing `LogicException` or `RuntimeException`
  under `catch (LogicException)`, `catch (DomainException)`, `catch (UnexpectedValueException)`: before the
  `RuntimeException` reached the third catch (a subclass may be one), now it does not (the class is exact): the blocks
  reached go from the first and third catch and the exit to the first catch and the exit, and only the try's earlier
  positions reach the third catch's echo. Stated as `ThrownClass::orSubclass('RuntimeException')` the old answer
  comes back (a new assertion of the same test).
- **The composer** decided by exact classes already; its 15 decisions in the core's tests and 99 in phpstan-nette's
  are unchanged (phpstan-nette states `Nette\NotImplementedException`, which nette/forms' `Container::__clone()` throws
  as `new`, so exact is right). phpstan-spaghetti states `terminating()`, which decides no catch.
- **Added**: the 16 pairs of `PhpstanCatchResolverTest` (not logged: the resolver is asked directly), the 8 functions
  of `Fixtures/ScopeFeed/thrownClasses.php` (16 routes: the scope tier and the syntax tier of each), the or-subclass
  variant above, and 2 `SoundnessTest` methods (4 composer decisions: an exact `LogicException` past `catch
  (DomainException)` false, then taken by `catch (LogicException)`; or a subclass: null, then taken).

**What the dependents change.** phpstan-nette's two `TerminatingOperations::throwsAt()` return a list now:
`src/Component/Tracing/AttachmentTraceHooks.php` and `src/Forms/Tracing/FormsTraceHooks.php`, `): ?string` →
`): ?array` with `@return non-empty-list<string>|null`, `NotImplementedException::class` →
`[NotImplementedException::class]`. With that patch its `tests/Unit` pass as before. phpstan-spaghetti changes
nothing; when it moves `FileFlow::assumeTerminating()` from `terminating()` to `throwing()`, the classes of
`Typing\IncludeEnds` come from PHPStan's types of the thrown expressions, so they are `ThrownClass::orSubclass()`
(`Throwable`: any, `null`).

## 2. Only a position that may throw leads into a try's catches

Commits `a76a5f5` and `6c81e1b` (a copy of a variable keeps throwing: its read warns when the variable is undefined),
measured together against `e94939d`
([general-semantics.md](general-semantics.md#only-a-position-that-may-throw-leads-into-a-trys-catches-2026-12-06)).
Logged: for every body the builder builds, the effects in its tries and those in a block with a throw edge (a quiet
statement after a position that may throw in the same block still counts: an upper bound).

| | core fixtures (930 bodies) | phpstan-spaghetti (4,062) | phpstan-nette (6,882 / 6,878) |
|---|---|---|---|
| bodies with a throw edge | 39 → 37 | 74 → 71 | 59 → 59 |
| effects in a try | 271 | 416 | 201 / 204 |
| — in a block with a throw edge | 271 → 254 | 416 → 333 | 201 → 197 |
| test outcomes changed | 21 assertions (below) | none | none |

(The core fixtures: every function, method, closure and arrow function under `tests/`, parsed and built without a
scope. phpstan-nette's and phpstan-spaghetti's: the bodies their `tests/Unit` build; phpstan-nette builds a few bodies
more or less from run to run, facts it caches, so its counts are near, not equal.)

- **The core's tests.** `ControlFlowTest` (1 answer: a finally's write no longer reached from before the try's first
  write) and `TerminatingOperationTest` (20: the writes of literals before a stated termination no longer reach the
  catches, `write@2|write@4 possible` becomes `write@4 certain` throughout; the end and the stop after an exit run
  NEVER / CERTAIN where they were POSSIBLE; a stated `exit()` in a try: no write reaches the catch, the finally or the
  end, as the ruling on exits says). Each is the precision the ruling asked for, none unsound.
- **The generated bodies** (`ControlFlowDifferentialTest::compare()`, now with literal writes by quiet statements):
  0 unsound answers before and after, with and without the scope tier's literals; of 6,098 answers (5,204 with the
  literals) 156 (126) changed, all narrowing: a reaching write fewer (24; 28), an undefined state reached from two
  positions merged (16; 5), `reaches`/`ranBefore` POSSIBLE → NEVER (42 each; 24, 14) or → CERTAIN (11; 15),
  `changedBetween` POSSIBLE → NEVER or CERTAIN, CERTAIN → NEVER (101; 73). The `imprecise` count (answers a run does not
  reach) stays 464 (209): the generated tries hold calls that may throw between the literal writes.

## 3. A call that never returns exits or throws any class

Commit `5946401` (its PHP 7.4 test fix `2a89afd`), against `a76a5f5`
([general-semantics.md](general-semantics.md#a-call-that-never-returns-exits-or-throws-any-class-2026-12-06)). Logged:
each never call the scope tier ends a path at (how surely a catch takes it, the blocks and edges its path goes to), and
each time the composer ends the paths after a never-returning call (how many, the ways out).

| | core | phpstan-spaghetti | phpstan-nette |
|---|---|---|---|
| scope tier: never calls logged | 8 → 10 | 1 → 1 | 0 → 0 |
| — changed | 1 (caught NEVER → POSSIBLE) | 0 | — |
| — added by the new test | 2 | — | — |
| composer: ends logged (with paths) | 2 → 3 | 0 → 0 | 399 → 399 (23) |
| — changed | 2 (throw → throw and exit) | — | 23 (throw → throw and exit) |
| — added by the new fixture | 1 | — | — |
| test outcomes changed | none of the existing | none | none |

- **The scope tier.** The one changed record is `ScopeFactsTest::testANeverCallInATryEndsItsPathToo` (`try { stop($m);
  $m = 1; } catch (E $e) {}`): caught NEVER → POSSIBLE; what it asserts (the echo after the try not reached from the
  stop, only `$m = 0` reaching it) stays, the throw edge the call's block kept reached the same catch. Every other
  record is a never call outside a try (caught NEVER, its path to the exit, as before).
- **The composer.** phpstan-nette's 23 ends with a path (376 more end no path) now leave by an exit too: none of its
  tests asserts a way out of a never call. The core's two existing ones are in `ComposerTest`'s fixtures, whose
  assertions do not ask for the way out either; the added one is `SoundnessPhp85Test`'s `NeverReturning::inATry()`.

**What the dependents change.** Nothing for either item; their `tests/Unit` pass unchanged over each commit.
