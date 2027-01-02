Maintainer documentation; the user-facing guide is ../../README.md.

# Testing

## Temporary files

- A test creates temporary paths only through `Toolkit\TempDirectory`: `path()` under the system temp directory,
  `inProject()` under the project root. Both are removed when the process that asked for them ends, not by a forked
  child of it.
- `make tests` (`tools/tests/run.php`) points the temp directory of every process of the run (`TMPDIR`) into the
  directory of the run, removed when the run ends, and fails when anything but PHPStan's own directories is left there.
- A failed run keeps its complete output as plain text in `var/tests/failed/<UTC time>-<pid>.log`, named by its last
  line; read the failure there instead of running the tests again. The ten newest logs are kept, a passing run leaves
  none.
- PHPStan keys a test container by its `tmpDir` and the whole environment. The run therefore passes
  `--no-test-tokens` to paratest (its tokens differ per worker and run), and one run per checkout at a time gets the
  fixed directory `var/tests/run`, whose compiled containers are kept in `var/tests/containers` (emptied past 1000
  files); a concurrent run of the same checkout gets a random `var/tests/run-*` and compiles its own.
- A configuration file a test container includes has a fixed path (`var/tests/<name>.neon`), or every run compiles
  the container again.
- A run first removes this repository's leftovers older than six hours: `var/tests/run-*` and the `TempDirectory`
  roots of direct PHPUnit runs.
- The run passes every process an ini through `PHP_INI_SCAN_DIR`: where PHPStan ships one for the running PHP, its
  turbo extension and `phpstan.restarted=1`, so a spawned PHPStan does not restart.
- `make coverage` runs through the same script and adds its own ini ([coverage-gaps.md](coverage-gaps.md)).

## Windows

CI runs the tests of the group `windows` on Windows. A test belongs there when what it covers depends on the operating
system: paths read from the file system, processes, locks. Path handling itself is tested with the paths of both systems
as data (`FilePathsTest`), on every system.

## The test domain

`tests/Unit/TracedValueHooks.php` is the domain the composer and soundness fixtures are written in:

- `new Traced()` creates a traced object; `mark('name', $value)` records the mark with the objects the value may be.
- A call handed a traced value (as receiver or argument) is followed; what an unread call is handed, or what leaves
  the trace's sight, is recorded as a mark too.
- `clone $unclonable` always throws, `clone $afterFirst` throws once the path surely marked `first`, an include of
  `throwing.php` always throws.
- A condition naming `known()`, `->known` or `$known` entered on an outcome is a mark `<condition>=<outcome>`; a path
  already holding the other outcome does not enter.
- `new EventHolder()` is an object of the domain; a call on it naming no method is an event, its handlers those the
  path appended.
- With the trait `AssignmentMarks` an assignment is marked `<where>:<place> after <marks>`, `<where>` being `leaf`
  (`TraceHooks::leaf()`), `at` (`PositionEffects::assigned()`) or `split` (`PositionEffects::splitLeaf()`); a place
  applied twice before its statement's leaf ended is `again:<place>`.

## Generated bodies of the differential tests

`ControlFlowDifferentialTest` (bodies from `tests/Unit/Facts/GeneratedBodies.php`) and `ObjectDifferentialTest` run
generated bodies and compare what happened with what the facts answer:

- Conditions, subjects and iterations come from inputs (`Probe`).
- Each write's value is a token `Probe` logs before the write (a call, or a literal written by a statement that cannot
  throw), so a run observes every write; each marker logs itself and the value of a variable.
- The object bodies (`ObjectProbe`) record at each marker, per variable and property, `spl_object_id()`, the creating site and whether
  it is the site's latest object.
- An observation the facts exclude is an unsound answer, and so is a certain answer an observation contradicts.
- Tests count, never time. `FreedIds` detects a freed id by creating objects until one takes it or a run of new ids
  shows every freed id taken.
