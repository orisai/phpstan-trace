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

**Not released yet.** The code was extracted from [orisai/phpstan-nette](https://github.com/orisai/phpstan-nette) on
2026-11-29. Nothing is released, everything may change.

The framework-neutral core for PHPStan extensions which follow what code does across methods and files: a
path-sensitive, interprocedural walk over method bodies and file-level scripts, with hooks through which an extension
says what matters for its domain, and stores of the traced answers with the files they depend on. It is shared by
[orisai/phpstan-nette](https://github.com/orisai/phpstan-nette) and
[orisai/phpstan-spaghetti](https://github.com/orisai/phpstan-spaghetti); it knows nothing of a framework.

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
			traceModelledBodies: false # trace the bodies a model replaces instead of running the models
			buildWorkers: null # processes of the build before the analysis; null as many as PHPStan's own
			countTestDoubles: true # in a closed project, test doubles keep the classes they extend open
```

Your code (first-party, traced) is the `paths` of your configuration.

Whether your code is a project or a library is PHPStan's own `projectType`: `open` (PHPStan's default) a library, whose
tests exercise its API and count as its usage, `closed` a project, whose tests are probes and do not count. An
application sets it once, for PHPStan and for every extension built on the core:

```neon
parameters:
	projectType: closed
```

In a `closed` project, a non-final class no class of your `paths`, `scanFiles`, `scanDirectories` or test paths extends
(no subclass overriding the method, for a method; redeclaring it, for a constant) is read as final, an abstract class
too (its code runs in its subclasses, which decide), and an interface no class implements; vendor never counts, nor does a file `excludePaths`
excludes from scanning (`analyseAndScan`, or the flat list): a subclass you keep there is yours to answer for. A file
excluded from analysis only (`analyse`) still counts, as PHPStan still knows its classes. A class declared by `eval()`
or named by a `class_alias()` whose arguments are not literal is not read either. `countTestDoubles` (default `true`)
decides whether your test doubles count as subclasses, one switch for both kinds: those your tests create (PHPUnit,
Mockery, Prophecy; such a double may override any method that is not final and skip the constructor) and those your
tests declare (a class of your test paths extending yours, counted by the methods it declares). With `true` a class
your tests double is not read as final, as a double of it runs. With `false` only production code counts: a finding
that relies on a class no double was counted for says so in its tip ("Its test doubles are not counted."), so the
certainty it states holds for production code only.

## Development

```sh
make update                       # install the dependencies
make profile PROFILE=php74        # install a dependency profile of tools/profiles into vendor-<name>
make cs                           # coding standard (make csf fixes)
make lint                         # parse src and tests on PHP 7.4
make phpstan                      # static analysis
make tests                        # tests, make tests PROFILE=<name> with a profile
make tests-profiles               # tests with every profile
make gates && make gates-check    # run and record every gate on HEAD, see docs/internals/gates.md
```

Before keying anything by `spl_object_id()`, read [docs/internals/object-identity.md](docs/internals/object-identity.md):
when an object id is safe, the allowed patterns, how to test them and the convention test that lists every call.
