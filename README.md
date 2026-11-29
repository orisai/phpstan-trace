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
			packageType: null # project or library; null reads the type of the root composer.json
			testPaths: null # your test code; null reads the root composer.json's autoload-dev paths
			traceModelledBodies: false # trace the bodies a model replaces instead of running the models
			buildWorkers: null # processes of the build before the analysis; null as many as PHPStan's own
```

Your code (first-party, traced) is the `paths` of your configuration.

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
