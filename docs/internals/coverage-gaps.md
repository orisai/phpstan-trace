Maintainer documentation; the user-facing guide is ../../README.md.

# Coverage gaps

Every uncovered line of `src/` is tested, deleted, marked untestable at the code, or in the backlog
`tools/coverage/gaps.json`, which only shrinks.

## Running it

- `make coverage [PROFILE=<name>]` runs the whole suite with pcov and writes `var/coverage/executed-<id>.json`.
- `make coverage-check` runs `make coverage` on every profile of `tools/coverage/config.json` and then the check;
  `COVERAGE_RUN=0` checks the last runs without running the tests again. Each profile needs `make profile` and pcov
  for its PHP.
- `make coverage-gaps [COVERAGE_RUNS="<executed.json> ..."] [BASE=<rev>] [COVERAGE_SUMMARY=<file>]` runs the check
  alone; the summary appends the result as Markdown.
- `make coverage-shrink [BASE=<rev>]` checks in seconds, without coverage data, that the backlog adds no entry and
  weakens no class against the base revision; the `Coverage backlog` job of CI runs it on every push and pull request.
- `make coverage-report [DEPENDENTS=<executed.json>,...]` prints the coverage per namespace and writes
  `var/coverage/gaps.json` (every gap with its class), `clover.xml` and `html/`.
- With `DEPENDENTS`, the report also names the gaps the dependent packages' suites execute.
- `make coverage-baseline` rewrites the backlog to the gaps of the runs: classifications kept, new gaps
  `unclassified`, stale entries dropped.
- `make tests-coverage-tool` runs the tests of the tool.
- `make coverage COVERAGE_TURBOCOV=<path to turbocov.so>` records with turbocov instead of pcov.

## Untestable code

Code no test can execute (a guard of an IO failure, of a race, of malformed external data, of a dependency's
internals; a target only PHPStan reads) is marked where it is, with the reason in a few words on the same comment:

- `return null; // @codeCoverageIgnore <reason>` ignores the line the comment ends.
- `// @codeCoverageIgnoreStart <reason>` … `// @codeCoverageIgnoreEnd` ignores the lines from the one to the other.
- `@codeCoverageIgnore <reason>` in the doc comment of a function, method, class or trait ignores all of it.
- A mark without a reason fails the check.
- The gap tool, the clover report and Coveralls count the same lines: the executable lines without the marked ones.
  The tool reads every form itself and writes the reports from its own lines: php-code-coverage reads the line forms
  only without a reason, and after a `// @codeCoverageIgnoreEnd` whose `Start` it did not recognise it ignores
  everything up to the file's next `End`.

## The backlog

- An entry is `{"key": "<key>", "class": "missing-test|unclassified", "reason": "<the test it is owed>"}`.
- An entry's class changes only to one that says as much of its gap: `unclassified` to `missing-test`. Code no test can
  reach is not listed: delete it, or mark it untestable at the code.
- `at` is the gap's position, informative only; an entry may carry `effort` (S, M, L) and `priority` (1 certainty and
  soundness, 2 behaviour, 3 diagnostics).
- A gap's key is `<Class>::<method>#<hash>`, the hash of the method's name and the code of the gap's lines; comments,
  whitespace and lines elsewhere in the file do not change it, an edit of the gap's code does. A second identical gap
  of one method gets `~2`.
- A gap is a maximal run of uncovered executable lines of one method (closures belong to their method).

## The check

- It merges the coverage of every profile of `tools/coverage/config.json`: version-gated code runs only on its profile.
  The listed profiles are the fewest whose merge executes every line all profiles execute.
- It fails on an uncovered gap the backlog does not hold, on an entry no gap matches, on an entry the base revision's
  backlog does not hold, on an unknown class and on a mark without a reason.
- The base is `BASE`, by default the merge base with `origin/v1.x`.

## The weekly run

`.github/workflows/coverage.yaml` runs on Thursdays on `v1.x` and on demand (`workflow_dispatch`, also on another
branch): it records the coverage of each profile, checks their merge against the backlog, uploads the clover report to
Coveralls and lists the result in the run's summary. The backlog is held to the commit of the last green run on
`v1.x`. Pushes and pull requests run no coverage.

When it is red:

- **A recording job failed**: a new release of a dependency broke a profile. The job names the profile; it installs
  the newest versions its PHP allows, so compare the versions its `Composer` step lists with the last green run's, and
  reproduce with `make profile PROFILE=<name>` and `make tests PROFILE=<name>`. Code that differs per version checks
  the version where it differs (`PHP_VERSION_ID`, the dependency's own API); add the support there with a test, and a
  profile in `tools/profiles` (listed in `tools/coverage/config.json` when it alone executes a line) when no profile
  installs that version.
- **The check failed**: the summary lists the uncovered code by file and method. Write the test that executes it;
  delete the code when nothing can reach it, with the proof (no caller, no registration, no extension interface, no
  reflection; for a guard, why the excluded input cannot arrive); or mark it untestable with the reason. A stale entry
  is removed.

## How it records

- `tools/coverage/ini.php` writes an ini that enables pcov for `src/` and the orisai PHPStan packages in vendor
  directories and prepends `tools/coverage/prepend.php`.
- `make coverage` runs the tests through `tools/tests/run.php` as `make tests` does, with `COVERAGE_INI_DIR` naming
  that ini's directory: the run adds it to `PHP_INI_SCAN_DIR`, which every child process inherits.
- A coverage run stops PHPStan's restart even without the turbo extension, as the restarted process would not record.
- A coverage run shares no OPcache file cache: OPcache's optimizer drops and moves the lines pcov records.
- The PHPStan test containers of coverage runs are kept like those of `make tests`, under keys of their own, as the
  environment differs.
- `prepend.php` records in every process where `COVERAGE_PARTS_DIR` names a directory: PHPUnit's workers, spawned
  PHPStan processes, their workers, the core's `SpawnedRunner` subprocesses and fixture scripts.
- Each process writes one part, `<pid>-<random>.part`, from a shutdown function registered before any other code runs.
- A worker of the core's `ForkedRunner` ends with `SIGKILL`, without shutdown functions; right before the kill it calls
  `orisai_trace_before_forked_exit()` when that function exists, and `prepend.php` defines it to write the worker's
  part. The function is a seam of the test tooling, no API: nothing else defines it, and without it the kill is
  unchanged. Its name is the core's, as the dependents' copies of the tool define the same function.
- A process that ends without running shutdown functions otherwise records nothing: a process killed from outside, one
  started with `-n` or with a cleared environment.
- `tools/coverage/collect.php` unites the parts of a run and fails on an unreadable part or when no PHPStan process
  recorded a line.
- PHPUnit's own coverage driver is not used, as it clears pcov's data between tests.
- The executable lines are php-code-coverage's.
- A line is covered when its statement ran: a line of the statement outside its nested statements executed.
- A function, `case`, `catch`, `finally` and `else` is covered when any of its lines executed.
- A function with an empty body has no executable line.
- With these rules pcov and turbocov give the same answer.
- turbocov refuses an OPcache with the optimizer on, which PHPStan's workers and `SpawnedRunner` subprocesses enable, so
  those processes fail under it.

## The tool

- `tools/coverage/` is the same in orisai/phpstan-trace, orisai/phpstan-nette and orisai/phpstan-spaghetti, except
  `config.json` and `gaps.json`; a change goes to all three.
