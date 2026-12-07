Maintainer documentation; the user-facing guide is ../../README.md.

# PHPStan's listed side effects as call defaults: what it changes

The scope tier's default `CallEffect` now reads PHPStan 2.4.0's `getSideEffects()` for a callee the call binds
([general-semantics.md](general-semantics.md#phpstans-listed-side-effects-as-call-defaults-2026-12-04)). Measured
2026-12-04 by a differential run: the core's `src` before (31dab5f) and after, each instrumented in a scratch copy to
log every call `ScopeFeed` feeds with its effect key, and every scope-tier object event, discarded copy and rebinding
by unknown code (`ObjectFlow::build()`, `unknownCode()`), over:
- the core's whole test suite (its fixtures are the core's corpus), with the new fixture
  `tests/Unit/Facts/Fixtures/ScopeFeed/sideEffects.php`;
- phpstan-spaghetti `tests/Unit` and phpstan-nette `tests/Unit/Forms`, `tests/Unit/Component`,
  `tests/Integration/Forms` at their committed HEADs (a7a2b41, 3c4ec9e5) with the core's `src` overlaid;
- phpstan-nette's profiling application.

## Counts

| | core | phpstan-spaghetti | phpstan-nette |
|---|---|---|---|
| distinct call sites fed | 41 | 378 | 0 |
| call effects changed | 8 | 49 | 0 |
| — now `pure()`-like (only objectless effects: no modification, no unknown code) | 4 (`rand` ×2, `var_dump`, `getStaticProperties`) | 33 (`rand` ×30, `getenv`, `DateTime::createFromFormat` ×2) | 0 |
| — receiver never modified (with arguments) | 1 (`setStaticPropertyValue`) | 0 | 0 |
| — arguments only (unknown code still runs) | 3 (`preg_match`, `array_push`, `settype`) | 16 (`preg_match` ×8, `parse_str` ×3, `array_push`, `array_unshift`, `array_splice`, `settype`, `similar_text`) | 0 |
| possible modifications dropped (object events POSSIBLE → NEVER) | 4, all in the new fixture | 0 | 0 |
| unknown-code events dropped | 21, all in the new fixture | 0 | 0 |
| write-backs dropped | 0 | 0 | 0 |
| identities kept (by-reference bindings no longer rebound by unknown code) | 0 | 0 | 0 |
| discarded copies changed | 0 | 0 | 0 |
| test outcomes changed | none (250 tests) | none (1,961 tests) | none (655, 184 and 109 tests) |

Outside the new fixture the changed effects are of calls handed no object (strings, arrays, nothing), so no object
answer moves. phpstan-nette does not use `ScopeFeed`, the object facts or `CallScope::getEffect()`; phpstan-spaghetti
feeds the scope tier but reads neither the call effects nor the object facts. So no finding of either dependent can
change, and none did.

## Each kind, before and after

From the new fixture (`ScopeFeedTest::testListedSideEffectsOfACalleeTheCallBindsDropTheModifications`):

- **Possible modification dropped, unknown code dropped** (`var_dump($printed)`, effects `io.output`): before, the
  argument `$printed` was a possible modification (reason `unknown`) and the call ran unknown code, a possible
  modification of every object that had escaped (`$printed`, `$logged`, `$logger`, `$list`, `$mirror`, `$stored`,
  `$reader`, `$dumped`, the closure); after, the argument is NEVER (reason `sideEffects`) and the call has no
  unknown-code events.
- **Receiver never modified** (`$mirror->setStaticPropertyValue('p', $stored)`, `Mirror` a final subclass of
  `ReflectionClass`, effects `writes-global`): the call event on `$mirror` and the argument event on `$stored` go from
  POSSIBLE to NEVER; the call still runs unknown code (a global write), so both stay possibly modified through it.
- **Receiver read only** (`$reader->getStaticProperties()`, `reads-global`): `pure()`-like, the call event NEVER and
  no unknown code.
- **Arguments only** (`preg_match($pattern, $subject, $matches)` in `calls.php`): `a(0=0,1=0)`, the pattern and the
  subject never written; `$matches` keeps its by-reference write.
- **Unchanged**: `$logger->log($logged)` on a user method (PHPStan lists no effects for user code, `others` is
  `hasSideEffects()`, Maybe for a `void` method: Yes); `usort($list, …)` (its callback is not a called parameter in
  PHPStan's list, but a parameter declared `callable`: the callable's effects are not the callee's); `print_r()` (no
  metadata entry).

## The profiling application

phpstan-nette's generated application (`tools/profiling/generate.php … 30 50 15 30 300`, `buildWorkers: 1`, one
process through `tools/profiling/run.sh`, the core's `src` overlaid): the MD5 of the raw error output (`run.sh`'s
`.out`, 8,632 lines with `--debug`, 7,889 without) with the scratch directory removed from the paths, of the first
run (`--debug`, cold), the priming run and the warm run (both without `--debug`):

| | first run | prime | warm |
|---|---|---|---|
| before | `389493fdddf44b5fcce622af9370366f` | `71330982eabf430194c5a2ef4d5e09fa` | `71330982eabf430194c5a2ef4d5e09fa` |
| after | `389493fdddf44b5fcce622af9370366f` | `71330982eabf430194c5a2ef4d5e09fa` | `71330982eabf430194c5a2ef4d5e09fa` |

Identical. (Digests of the outputs with their absolute paths depend on where the application is generated, so they
are not comparable with digests taken elsewhere.)

## Closed project (2026-12-06)

`ScopeFeed::boundByCall()` asks `Hierarchy\Finality` ([class-hierarchy.md](class-hierarchy.md)) when the language does
not bind the call: in a `closed` project, a method of a non-final class that no scanned subclass overrides is bound to
the declared method (reason `sideEffectsClosedProject`). PHPStan lists no effects for user methods, so the
differential is limited to project classes extending a built-in class with listed effects:

| Call (fixture `ScopeFeedClosedProjectTest`) | open | closed |
|---|---|---|
| `$moment->add($interval)`, `Moment extends DateTime`, no subclass | argument possibly modified | never modified (`sideEffectsClosedProject`) |
| `$kept->add($interval)`, `KeptChild extends Kept` without `add()` | possibly | never (`sideEffectsClosedProject`) |
| `$overridden->add($interval)`, `OverridingChild` declares `add()` | possibly | possibly |
| `$sealed->add($interval)`, `final class Sealed` | never (`sideEffects`) | never (`sideEffects`) |
| `$abstractKept->add($interval)`, `abstract class AbstractKept`, its subclass without `add()` (2026-12-07; was possibly in both) | possibly | never (`sideEffectsClosedProject`) |
| `$abstractOverridden->add($interval)`, its subclass declares `add()` | possibly | possibly |

phpstan-nette-benchmark (copied, `make findings` with both branches, the four combinations of `projectType` and
`countTestDoubles`): the findings of all four combinations are identical and equal to the benchmark's `expected/`; the
application extends no built-in class with listed effects and has no test code.
