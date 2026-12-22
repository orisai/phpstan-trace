Maintainer documentation; the user-facing guide is ../../README.md.

# Supported versions

One row per line (`major.minor`) of a package: the lowest release supported and the newest release checked against
the internal symbols of [phpstan-2.4.md](phpstan-2.4.md#internal-phpstan-symbols-the-core-uses), with the day of that
check. `composer.json` allows exactly these lines, each from its lowest release (`~2.4.0`), so a new PHPStan minor is
not installed until it is checked and added, while its patch releases are.

| Package | Line | Lowest supported | Newest checked | Checked on |
|---|---|---|---|---|
| `phpstan/phpstan` | 2.4 | 2.4.0 | 2.4.1 | 2026-12-22 |
| `nikic/php-parser` | 5.10 | 5.10.0 | 5.10.0 | 2026-12-22 |

## The checks

`Unit\Architecture\SupportedVersionsTest`, in the suite, checks the constraints of `composer.json` against the table.
`Releases\NewestReleasesTest`, left out of the suite (`make tests-releases [PROFILE=php74]`, the `Newest releases` CI
job on every push and on Mondays, which no status check requires), fails when an installed release is newer than the
newest checked one of its line, a patch release included, naming both.

## Checking a release

1. Diff the release against the newest checked one (the tags of phpstan/phpstan-src) for every symbol and behaviour
   [phpstan-2.4.md](phpstan-2.4.md) names, and read its release notes.
2. Install it (`make update`, `make profile PROFILE=php74`) and run the suite on it, and the suites of
   orisai/phpstan-nette and orisai/phpstan-spaghetti.
3. Follow what changed, then raise the newest checked release and its day in the table.
