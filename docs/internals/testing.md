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

## Already green files

A push to `v1.x` runs a workflow in full unless the same workflow already succeeded on the same files; then its jobs are
skipped and its status check is green. `.github/workflows/already-green.yaml`, called by the job `already` of each
workflow, decides:

- It compares the Git tree, not the commit, with the last 100 successful push runs of the workflow, so a fast-forward
  and a rebase merge of a branch that was green and up to date are both skipped.
- A branch which was behind `v1.x`, or was rebased without a CI round, has files `v1.x` does not: the run is full.
- On any doubt the run is full: a run still in progress, failed or cancelled, an error of the API. It never waits.
- Only the first attempt of a push asks. A scheduled run, a manual one and a run started again are full.
- Same files are not same dependencies: no lock file is committed, so a release published between the two runs is not
  tested by the skipped one. The scheduled runs test it.
- `Coverage backlog` and `Text` run always: they compare with the previous commit of `v1.x`, on a branch with the merge
  base.
- A run that tests less than the whole suite must not succeed under the name of the workflow: it would count as green.
- A workflow calls it with a job `already` (`uses`, `permissions: actions: read`); its jobs take `needs: "already"` and
  an `if` of `!cancelled() && needs.already.outputs.green != 'true'`, as a job needing a skipped one is skipped without
  `!cancelled()`. The file names nothing of the repository and is the same in orisai/phpstan-trace,
  orisai/phpstan-nette and orisai/phpstan-spaghetti.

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
