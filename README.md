<h1 align="center">
	<img src="https://github.com/orisai/.github/blob/main/images/repo_title.png?raw=true" alt="Orisai"/>
	<br/>
	PHPStan Trace
</h1>

<p align="center">
	Path-sensitive tracing of PHP code for PHPStan extensions
</p>

<p align="center">
	💸 If you like Orisai, please <a href="https://orisai.dev/sponsor">make a donation</a>. Thank you!
</p>

<p align="center">
	<a href="https://github.com/orisai/phpstan-trace/actions?query=workflow:CI+branch:v1.x"><img src="https://github.com/orisai/phpstan-trace/actions/workflows/ci.yaml/badge.svg?branch=v1.x"></a>
	<a href="https://packagist.org/packages/orisai/phpstan-trace"><img src="https://badgen.net/packagist/dt/orisai/phpstan-trace?cache=3600"></a>
	<a href="https://packagist.org/packages/orisai/phpstan-trace"><img src="https://badgen.net/packagist/v/orisai/phpstan-trace?cache=3600"></a>
	<a href="https://choosealicense.com/licenses/mpl-2.0/"><img src="https://badgen.net/badge/license/MPL-2.0/blue?cache=3600"></a>
</p>

##

**Not released yet.** Everything may change.

The framework-neutral core for PHPStan extensions which follow what code does across methods and files: a
path-sensitive, interprocedural walk over method bodies and file-level scripts, with hooks through which an extension
says what matters for its domain. It is shared by [orisai/phpstan-nette](https://github.com/orisai/phpstan-nette) and
[orisai/phpstan-spaghetti](https://github.com/orisai/phpstan-spaghetti).

## Installation

An extension built on the core requires it; once released:

```sh
composer require orisai/phpstan-trace
```

## Configuration

The extensions built on the core include its `extension.neon`. Its options, with their defaults:

```neon
parameters:
	orisai:
		trace:
			testPaths: null # your test code; null reads the root composer.json's autoload-dev paths
			additionalTestPaths: [] # test code beside those, which Composer does not autoload
			traceModelledBodies: false # trace the bodies a model replaces instead of running the models
			countTestDoubles: true # in a closed project, test doubles keep the classes they extend open
```

The build before the analysis runs in processes of its own and follows PHPStan's settings for the analysis:

```neon
parameters:
	parallel:
		maximumNumberOfProcesses: 4 # fewer processes use less memory
		loadLimit: 0.5 # the part of the CPU cores to use
		processTimeout: 1800.0 # seconds one process may take over one file; PHPStan raises less than 600 to 600
```

A process that exceeds `processTimeout` ends the run with an error. When the system kills a process, usually for lack of
memory, the build computes its part again and prints a note: lower `maximumNumberOfProcesses`.

Your code (first-party, traced) is the paths given to PHPStan, in the configuration or on the command line alike. Where
you also run PHPStan over a part of the project, declare all its `paths` in the configuration.

Set PHPStan's `projectType` once, for PHPStan and every extension built on the core: `open` (PHPStan's default) for a
library, whose tests exercise its API and count as its usage, `closed` for an application, whose tests do not count:

```neon
parameters:
	projectType: closed
```

In a `closed` project a class, method or constant nothing of your `paths`, `scanFiles`, `scanDirectories` or test
paths extends, overrides or redeclares is read as final, and an interface nothing implements is read as having no
implementation. Vendor code does not count, nor do files `excludePaths` excludes from scanning (`analyseAndScan` or
the flat list): a subclass you keep there is yours to answer for. A subclass declared by `eval()` or named by a
`class_alias()` with non-literal arguments is not seen either.

With `countTestDoubles: true` your test doubles (PHPUnit, Mockery and Prophecy doubles and classes of your test paths)
keep the classes they extend open. With `false` only production code counts: a finding that relies on a class read
as final says so in its tip ("Its test doubles are not counted."), as its certainty holds for production code only.

## Development

```sh
make update                       # install the dependencies
make profile PROFILE=php74        # install a dependency profile of tools/profiles into vendor-<name>
make cs                           # coding standard (make csf fixes)
make lint                         # parse src and tests on PHP 7.4
make phpstan                      # static analysis
make tests                        # tests, make tests PROFILE=<name> with a profile
make tests-profiles               # tests with every profile
make tests-releases               # the installed PHPStan and php-parser were checked (not in make tests)
make text                         # comments and docs keep the text rules
make gates && make gates-check    # run and record every gate on HEAD
```

The maintainer documentation is in [docs/internals](docs/internals/README.md).
