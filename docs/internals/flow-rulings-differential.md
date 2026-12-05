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
