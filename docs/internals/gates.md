Maintainer documentation; the user-facing guide is ../../README.md.

# Gates

`make gates` runs every check CI would run on the committed state of the code and records the results; `make gates-check`
says whether a commit has a complete green record. A reviewer checks the record instead of running everything again.

## Use

```sh
make gates          # run the gates on HEAD and record them (refuses a dirty working tree)
make gates-check    # is the record of HEAD complete and green? exit 0 only then
make gates-check REV=<rev>
make gates-missing  # run only the gates the record of HEAD lacks, failed or that are stale
```

`make gates` prints one line per gate, `name exit=N duration`, with `(recorded)` for a result the record of the tree
already has and `(reused from <tree>)` for a result taken from another tree (below). It runs every gate even after one
fails and exits non-zero if any failed. `make gates-check` prints per gate `ok`, `FAILED (exit N, <log>)`, `MISSING`,
`STALE (inputs changed: <what>)`, `STALE (sibling dirty at run, not reproducible)` or `DIRTY`, and exits 0 only if
every gate is `ok` and, for HEAD, the working tree is clean.

The gates, in order (`tools/gates/config.sh`): `tooling` (`make tests-tooling`, the tests of this tooling), `shellcheck`, `cs`,
`lint` (PHP 7.4), `lint-8.5`, `phpstan`, `tests` and `tests-<profile>` for each dependency profile (`php74`, `lowest`,
`php74-lowest`). The set `local` (`make gates SET=local`) holds them all. A full run
takes about 12 seconds.

The development tools of `composer.json` require their newest version that installs on every profile's PHP; the
libraries the package supports (`phpstan/phpstan`, `nikic/php-parser`) keep their real floors, which the `lowest`
profiles test, and allow the checked minor only ([phpstan-2.4.md](phpstan-2.4.md#the-floor)).

A reviewer: `make gates-check`. Exit 0 – nothing to run. Otherwise `make gates-missing` runs what the check named
and records it next to the rest; `make gates-check` again. To distrust a record and run everything: `make gates REUSE=0`.

## The record

`var/gates/<tree>/` (ignored with `/var`; the gates clear `var/tests` and `var/tools`, never `var/gates`), keyed by
`git rev-parse HEAD^{tree}`: a record is valid for exactly that content, whatever commit carries it.

- `summary`: the tree, each commit `make gates` ran on with that tree (`commit=`), and a line per run: start time,
  commit, mode (`full`, `resume`, `missing`, `dirty`), the dirty flag, the load average and the CPUs.
- `<gate>.rec`: `key=value` lines – `gate`, `command`, `exit`, `start`/`end` (ISO 8601, UTC), `duration`, `log`,
  `commit`, `dirty`, `sibling_dirty`, `inputs` (the hash) and the `in=` lines it is computed from: the command, the
  hash of the tracked inputs, each untracked input's blob hash, each tool's version line (`php -v`, PHPStan's
  `--version` of the profile's vendor directory) and the state of each sibling (none here). A reused result adds `reused_from`
  (the tree the gate ran on) and `reused_at`.
- `<gate>.log`: the full output of the gate (copied with a reused result).

`make gates` keeps the records of the last 20 trees (`keep`) and deletes older ones.

## Inputs and reuse

Each gate declares what its result depends on: tracked paths (`inputs`), files Git does not track (`untracked`: the
composer locks and the profiles' composer files) and tool versions (`tool`).
The hash is content-addressed – `git ls-tree -r <rev> -- <paths>` for the tracked paths, `git hash-object` for the
others – so it does not depend on mtimes. Docs, the README and the changelog are inputs of no gate.

On a tree without a result for a gate, `make gates` reuses a green, clean result of the same gate with the same inputs
hash from any kept record, so a docs-only commit costs seconds. `REUSE=0` turns reuse off.

`make gates-check` recomputes the hash: for a tree the tracked inputs cannot differ, so `STALE` means an untracked
input or a tool version changed since the run. The untracked inputs and the tools are read from this
machine now, also for `REV=`.

## Siblings

The package depends on no sibling checkout: `siblings=()` and no gate declares `sibling`.

## Dirty trees and resuming

`make gates` refuses a working tree with changes or untracked files that are not ignored. With `ALLOW_DIRTY=1` it runs
everything without reuse and marks the results dirty; they are never reused or accepted.

Before each gate it runs, it deletes `var/tests` and `var/tools` (the tests' directories, the PHPStan, PHPUnit and
PHP_CodeSniffer caches) and runs the gate with `TMPDIR` set to the emptied `var/tmp/gates`, so PHPStan's test
containers (`sys_get_temp_dir()/phpstan-tests`) start cold. The shared `/tmp/phpstan-tests` is neither used nor
cleared: other checkouts' tests may be using it.

A run stops starting gates when the next one, by its last recorded duration, would end past 540 s (`GATES_BUDGET`) and
exits 2; the same command continues. When the record of the tree is partial, `make gates` continues with the gates not
recorded yet (`resume`); `make gates-missing` (`ONLY_MISSING=1`) also runs the failed and stale ones. A gate killed
mid-run leaves no result and runs again.

## Porting

`tools/gates/gates.sh` is generic; `tools/gates/config.sh` lists the gates (`gate <name> '<command>'` followed by
`inputs`, `untracked`, `tool`, `sibling`), the paths to clear (`clean`), the private `tmpdir`, `siblings` and `keep`.
The Makefile targets `gates`, `gates-missing`, `gates-check` and `tests-tooling` call it.
