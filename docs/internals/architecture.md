Maintainer documentation; the user-facing guide is ../../README.md.

# Architecture

## Boundary

This package is the framework-neutral tracing core, extracted from orisai/phpstan-nette (`src/Tracing/` there, with its
history) on 2026-11-29 and depended on by orisai/phpstan-nette and orisai/phpstan-spaghetti. How it works:
[tracing.md](tracing.md); what the extensions may use: [public-api.md](public-api.md); its rulings:
[design-rulings.md](design-rulings.md).

May live here:

- what follows code across methods and files: control flow, calls, the identity of objects, file-level scripts and
  the includes between them;
- the extension points through which a dependent says what matters for its domain;
- the stores of traced answers and the files they depend on.

May not live here:

- knowledge of a framework or a library the analysed code uses: Nette, Latte, Kdyby, forms, components;
- code of a dependent (`OriPhpstan\Nette`, `OriPhpstan\Spaghetti`): a dependent extends the core, never the opposite way.

The core depends only on itself, PHPStan (with the PHP-Parser it bundles) and PHP. `Unit\Architecture\BoundaryTest`
fails on a reference to `Nette`, `Latte`, `Kdyby`, `Symfony`, `Doctrine`, `OriPhpstan\Nette` or `OriPhpstan\Spaghetti` in
`src/`: a qualified
name or an import in code, a qualified name in a PHPDoc comment or a string.
Its configuration, `extension.neon`, names no framework and no `orisai.nette` key either (`BoundaryTest`).

## Configuration

`extension.neon` defines every service under `orisai.trace.*` and the options under `parameters.orisai.trace`
(`testPaths`, `traceModelledBodies`, `buildWorkers`), validated by `TraceConfiguration`; a project or a library is
PHPStan's `%projectType%` (`Support\PackageType`). Every service
is named, so an analysis including the file twice (each dependent includes it) merges the definitions instead of
registering a service twice. The first-party code is the configured `paths` (`orisai.trace.projectPaths`). An extension
contributes through tags: `orisai.trace.bodyModels`, `orisai.trace.includeResolver`, `orisai.trace.traceLabeller`.


## Spawned workers

Where PHP cannot fork, `Support\SpawnedRunner` runs the jobs of a dependent's `Support\SpawnedJob` service in
subprocesses: PHPStan's main script with the `diagnose` command, the one command that boots the project's container and
hands it to extensions without analysing (`Support\SpawnedJobs`, a diagnose extension). PHPStan's own spawned workers
get the analysed paths of the command line as arguments of the `worker` command (`ProcessHelper::getWorkerCommand()`),
whose `CommandHelper::begin()` builds the container with them; `diagnose` takes no paths, no baseline to generate and
no editor-mode files, and PHPStan 2.4 has no `--paths-file`. A container is fully named by the arguments of
`ContainerFactory::create()`, each of them one of its parameters (`analysedPaths`, `analysedPathsFromConfig` and the
editor-mode files dynamic, the rest static), and by the environment it was built in, which `Configurator` folds into
the name of the compiled class. So (2026-12-13):

- The main process writes those arguments and a digest of all its parameters but `env` into each share
  (`Support\SpawnedContainer`). A subprocess compares the digest with the container its `diagnose` built from the
  forwarded configuration, level and autoload file. Where it differs (paths on the command line, `--generate-baseline`,
  `--tmp-file` with `--instead-of`), the subprocess builds the main process's container again with
  `ContainerFactory::create()` and the same arguments. A container whose digest still differs (a configuration file
  edited after the main process booted) is refused, and the main process runs those jobs.
- The subprocesses inherit the environment the main process built its container in: variables put since are taken
  out for the moment of spawning, through `putenv()`, because `proc_open()` with an environment of its own drops the
  empty ones. Each subprocess then loads the main process's compiled container instead of compiling one. The share and
  the class hierarchy's snapshot reach the subprocess as settings on the PHP command line, read with `get_cfg_var()`
  (`-d orisai_trace.spawned_jobs`, `-d orisai_trace.class_hierarchy`), not as environment variables (PHPStan's own
  spawned workers find the snapshot in an ini file of `PHP_INI_SCAN_DIR`, which PHPStan keeps out of the container's
  key, [class-hierarchy.md](class-hierarchy.md#invalidation)). Before, every
  subprocess compiled a container of its own, because its environment named its share: about 0.43 s of CPU each on
  phpstan-nette-benchmark, 28 subprocesses on a first run there.
- `--memory-limit` reaches the subprocesses as the main process's `memory_limit`, `--autoload-file` and `--level`
  as options of `diagnose`; `--xdebug` changes no container.
- Nothing is spawned outside PHPStan's command line, because a test's container has no main script a subprocess
  could start. Nothing is spawned in a subprocess, with `workers: 1`, or without `proc_open()` either.

Pinned by `SpawnedRunnerCommandLineTest`. In every case every job runs once in a subprocess with the main process's
parameters, class hierarchy (from its snapshot), memory limit and autoload file, and its answer is that of
`buildWorkers: 1`. The tmpDir holds one compiled container (two when a baseline is generated, because `diagnose`
builds its own container without the baseline), and a configuration edited after the boot sends the jobs back. Also
pinned by `SpawnedRunnerTest`.
