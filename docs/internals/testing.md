Maintainer documentation; the user-facing guide is ../../README.md.

# Testing

## Temporary files

- A test creates temporary paths only through `Toolkit\TempDirectory`: `path()` under the system temp directory,
  `inProject()` under the project root. Both are removed when the process that asked for them ends, not by a forked
  child of it.
- `make tests` (`tools/tests/run.php`) points the temp directory of every process of the run (`TMPDIR`) into the
  directory of the run, removed when the run ends, and fails when anything but PHPStan's own directories is left there.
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
