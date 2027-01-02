Maintainer documentation; the user-facing guide is ../../README.md.

# Architecture

## Boundary

This package is the framework-neutral tracing core, depended on by orisai/phpstan-nette and orisai/phpstan-spaghetti;
its history before the extraction is in orisai/phpstan-nette (`src/Tracing/` there). How it works:
[tracing.md](tracing.md); what the dependents may use: [public-api.md](public-api.md); the semantics of its facts:
[semantics.md](semantics.md).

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
`src/`: a qualified name or an import in code, a qualified name in a PHPDoc comment or a string.
Its configuration, `extension.neon`, names no framework and no `orisai.nette` key either (`BoundaryTest`).

### Contracts for several domains

Several domains are to share one walk of a body later (the merged walk, a new domain collecting its data on the same
run), so the core's contracts do not assume one domain per walk:

- a new neutral contract is added to the core; domain behaviour stays in the domain's hooks;
- a new core interface or store keeps per-domain state keyed by domain and asks a per-domain "opaque here" answer, so
  several domains' states can ride one walk, even while each domain runs its own;
- a store of traced results below a finished answer is keyed by the traced class or body, never by a domain's question.

## Configuration

`extension.neon` defines every service under `orisai.trace.*` and the options under `parameters.orisai.trace`
(`additionalTestPaths`, `traceModelledBodies`, `countTestDoubles`), validated by `TraceConfiguration`. Every
service is named, so an analysis including the file twice (each dependent includes it) merges the definitions instead
of registering a service twice. An extension contributes through tags: `orisai.trace.bodyModels`,
`orisai.trace.includeResolver`, `orisai.trace.traceLabeller`, `orisai.trace.traceDomain`. The names and their rules: [public-api.md](public-api.md#names-and-options).

### The first-party code is the paths given to PHPStan

One core service, `orisai.trace.projectPaths` (`ProjectPaths`), gives every domain its first-party code;
there is no option for it, and a test overrides the service's argument. Its paths, and those of every index over the
project's files, are `orisai.trace.givenPaths` (`GivenPaths`):

- the configured `paths` and the paths of the command line (`%analysedPaths%`, which PHPStan hands to its workers too)
  count the same, as where PHPStan looks a symbol up;
- a run over a part of the configured paths does not narrow them: it must draw the line where a whole-project run does,
  and the stores key on them;
- editor mode is no special case: `--tmp-file` and `--instead-of` are added to the usual command, paths included;
- `excludePaths` stay inside it: a vendored library excluded from the analysis is first-party code all the same, and
  subtracting it would change answers.

Every package asks `VendorBoundary` over these paths whether a file is first-party. phpstan-spaghetti's set of files whose
includes it follows (`FileUniverse`) is another question, the files PHPStan analyses: a file `excludePaths` leaves out is
reported as not seen where something includes it, never followed for lying in the paths.

### A project or a library is PHPStan's `projectType`

PHPStan's `parameters.projectType`, `closed` a project and `open` (its default) a library, is the one setting;
`Support\PackageType` answers `PROJECT` or `LIBRARY` from it. `TraceConfiguration` rejects an `orisai.trace.packageType`
item with a message naming `projectType`. The value is part of every store's salt as a PHPStan parameter
(`PhpstanConfigSalt`; PHPStan does not list it in `parametersNotInvalidatingCache`).

An application keeping the default `open` is read as a library, so its tests count as usage (in orisai/phpstan-nette a
`new Probed()` in a test makes an inject not configured possible); the READMEs tell an application to set
`projectType: closed`.

### Test code as evidence

`Support\TestCode` tells whether code in test files counts as evidence for an area: by default not in a project, whose
tests are probes, and counted in a library, unless the area's own option says otherwise. Test code is
the root package's `autoload-dev` paths, which no option takes away, and `additionalTestPaths`, for test code Composer
does not load. A dependent's `TestCode` gets them too. A test that needs a container without detected paths gives the
service a `ProjectInstalledVersions` without a root package.

## Loading and salting

- **Bootstrap files are loaded before the result cache is restored** (`Support\BootstrapFilesLoader`): PHPStan runs
  `bootstrapFiles` only right before the analysis, but `ResultCacheManager::restore()` already parses every changed
  file to compare exported nodes, and a `.latte` parse resolves `{templateType}` through runtime `class_exists()`. A
  class only a bootstrap-registered autoloader makes loadable would be unknown in that early parse, and the memoized
  result (in this process or a worker forked from it) would disagree with a cold run. The files are loaded with
  `require_once`, so PHPStan's own later run of them is a no-op. Without `BootstrapFilesRunner::mergeNewAutoloadFunctions()`
  they are left to PHPStan: loading them earlier would register their autoloaders before PHPStan snapshots
  `spl_autoload_functions()`, and BetterReflection would never learn about them.
- **Installed versions come from the install listing the package** (`Support\ProjectInstalledVersions`):
  `Composer\InstalledVersions` answers from the first registered install that knows a package, and PHPStan's phar
  registers its own bundled dependencies (nette/di, nette/utils, ...) before the analysed project's.
  `packageContaining()` never answers the root package: a file of the project itself is first-party.
- **A rule reading state outside its collected data tracks a per-run value**: a `CollectedDataNode` rule that reads or
  writes stores, indexes or files tracks `Support\RerunValueExtension`'s value, which no two runs share, so PHPStan's
  `reuseCollectedDataRuleErrors` never replays its errors (or skips its side effects) after that state moved.
- **The configuration salt** (`Support\PhpstanConfigSalt`) hashes what PHPStan's own result-cache meta
  (`ResultCacheManager::getMeta()`) holds about the configuration types depend on: the PHPStan and PHP versions, the
  PHP version analysed for, the parameters minus `parametersNotInvalidatingCache`, the installed packages, the
  bootstrap, stub and scanned files, the files of the extensions the inference asks (every tag of
  `InferenceInputs::EXTENSION_TAGS`), and what the configuration files declare besides parameters (a changed argument
  of a type extension's service). It leaves out
  what names one run (the analysed paths, the environment, the output level) and the meta extensions, the core's own
  pre-analysis build among them. Of the loaded PHP extensions it takes only what changes a reflection: the extension
  versions selecting PHPStan's stubs, and the symbols missing from the stubs that the project's paths mention
  (`Support\RuntimeOnlySymbols`, such as `spx_profiler_stop()`, unknown without the spx extension), so a profiler loaded
  for one run keeps the stores. The symbols are lowercased because a mention matches case-insensitively; where PHPStan's
  stubs map cannot be found, every internal symbol counts.

- **What the configuration gives the inference is read once** (`Support\InferenceInputs`), for the salt above and for a
  dependent's narrower one (orisai/phpstan-spaghetti salts by the packages registering extensions, not by every installed
  package). A configuration file of only `includes`, `parameters` and `parametersSchema`, such as a baseline, declares
  nothing else and adds nothing. Another NEON file counts by its lines outside those sections, comments aside, and
  is parsed only where its lines do not tell the sections: parsing every file of an analysis costs more than the rest of
  the salt.
- **A kept walk is valid while what it reflected is** (`Support\RecordedDependencies`): the files and packages PHPStan's
  own result cache would track for the walked file, a package by its version and a file by its content or by what it
  declares, and the symbols it did not find ([declaration-dependencies.md](declaration-dependencies.md#what-is-outside-the-file)).

## PHPStan internals

The core uses PHPStan's public API except where none exists; the internal symbols are listed in
[phpstan-2.4.md](phpstan-2.4.md#internal-phpstan-symbols-the-core-uses). In `Facts`, only `NodeScopeWalk` and
`WriteBackAdapter` reach internals:

- **`Facts\NodeScopeWalk`**: no public API walks a body outside `FileAnalyser` with its dependencies, so it uses
  `NodeScopeResolver::processStmtNodesInternal()` (`processFileNodes()` for a file's top level),
  `suspendNodeGatherers()`/`restoreNodeGatherers()`, `MutatingScope::toWalkScope()`,
  `pushExpressionResultStorage()`/`popExpressionResultStorage()` with a fresh `ExpressionResultStorage`,
  `MutatingScope::enterTrait()` and `DependencyResolver::resolveFileDependencies()`. A walk asked while PHPStan
  evaluates a node on demand (a type extension asking the type of a node no walk visited) turns that evaluation's
  modes off for its own walk, `returnStoredExpressionResults` and `consumeStoredExpression`: in them PHPStan answers a
  node from storage without visiting it and types a closure argument without walking its body, so the walk would see
  fewer nodes than where nothing is evaluated on demand. A trait method is walked under the
  name and visibility the using class's adaptations give it, as PHPStan's `TraitUseHandler` does. A walk PHPStan throws
  in walked nothing whole and answers null ([semantics.md](semantics.md#the-scope-pass)).
- **`Facts\WriteBackAdapter`**: the one reader of PHPStan's `VariableAssignNode`.
- **`Facts\ScopeFeed`** uses only the public API: the scope's types and method reflections, the reflection provider,
  the parameter acceptor selection and the parameter-out extensions by their tags; PHPStan's first-class callable nodes
  stand for their calls.

## Memory without the cycle collector

PHPStan turns PHP's cycle collector off (`gc_disable()` in its binary), and the collector's root buffer then stays
protected: a later `gc_enable()` and `gc_collect_cycles()` collect nothing. An object is freed by its reference count
only, so a syntax tree is freed only when nothing it holds leads back to it.

- **The facts of a body are kept on its nodes** (`VariableEffects::of()`, `ofStatements()`), and the facts hold nodes
  of the same tree, so a tree whose facts were computed is a cycle. Whoever drops a tree it parsed itself calls
  `VariableEffects::forget()` on it first (phpstan-spaghetti's `Includes\SourceFiles`). Facts held elsewhere stay
  whole; `of()` computes them again for the forgotten nodes.
- **Nothing the facts keep holds them back**: the scope tier (`ScopeFacts`) holds its facts weakly, as they keep it;
  a scope tier outliving its facts throws. `VariableEffectsReleaseTest` pins that a forgotten tree is freed with the
  collector off.
- **The scan facts are let go once the index is built** (`HierarchyFactsStore::flush()`), as the index holds what is
  asked; they are read again only for a changed file set.
- A node attribute holding another node of its tree (an ancestor, a body) is the same cycle on a smaller scale.

## Forked workers

`Support\ForkedRunner` runs the build's jobs in workers forked from the main process.

- The jobs of a worker that died (a signal, an exit, an unreadable result) run once more, in a quarter of the workers,
  at least one. Fewer workers need less memory, and a worker killed by signal 9 usually means the machine ran out of
  it. One round only: a job that kills every worker it runs in reaches the main process after two attempts.
- What is left after that round runs in the main process.
- The jobs of a worker that reported an error of its own (an exception it caught) run in the main process at once,
  without the second round, as the error would repeat.
- The first failure of a runner is reported once, with the jobs run again, and with the hint to run fewer workers after a
  signal 9: a lower `parallel.maximumNumberOfProcesses` of PHPStan.

- What every worker would build for itself is built before the fork: a runner given the class hierarchy builds it then,
  one given the configuration's salt computes it, which reads every analysed file
  (`ScannedFactsTest::testTheHierarchyIsBuiltBeforeAWorkerIsForked`). A dependent's runner passes
  `hierarchy: @orisai.trace.classHierarchy`.

Pinned by `ForkedRunnerTest`.

## Values computed once across the processes

A store on the disk publishes a finished value to the other processes, which does not stop two of them from computing it
at the same time. `Support\ComputedOnce` (`orisai.trace.computedOnce`, one service for every store) does: the first
process needing a value takes its lock, the others wait and read what it stored.

- **Only a process holding no lock waits.** A process already computing a value here computes a value it finds locked
  itself, so no two processes wait for each other, whatever cycles the values form. The price is a value computed twice
  where both askers were inside another one. A value many others need is therefore worth a round of the forked workers
  of its own before them, one job per value.
- **A store with a lock of its own computes under it without waiting here** (`withoutWaiting()`): a process holding that
  lock and waiting for a value would otherwise stop the process computing the value, once that one needs the lock. The
  other direction is safe while such locks are taken in an order without a cycle. A store waiting for its own locks
  inside such a computation (the form answers of phpstan-nette) asks `mayWait()` first, for the same reason.
- **No fork waits for its parent's lock.** A process forked while a value is computed inherits what is held, so it never
  waits either.
- **A value not to be shared is waited for once.** A provisional value ([tracing.md](tracing.md#questions-cycles-and-provisional-answers))
  is computed and left out of the store; a process which waited for it and finds nothing computes it without the lock,
  so such values are not computed one process after another.
- **A dead process holds nothing.** The system frees its lock, and the next process computes the value.
- **A fixed number of lock files**, by a hash of the key: nothing deletes them, since deleting one that is in use would
  let two processes lock the same key. Two keys sharing a file cost a wait, never a wrong value.

## The parallel settings of PHPStan

The build has no settings of its own for what PHPStan's `parallel.*` already says; both runners follow them.

- **`maximumNumberOfProcesses`**: the cap of the workers, `auto` with the cap of PHPStan's `Scheduler`
  (`Support\BuildProcesses`). The `workers` argument of a runner is `null` in every configuration; a number there is
  for tests, which need that many workers on a machine with fewer cores.
- **`loadLimit`**: applied by PHPStan's `CpuCoreCounter`, whose `getNumberOfCpuCores()` the workers are counted from, as
  the analysis's are. PHPStan passes no load average to the counter, so the limit is a part of the detected cores
  (0.5 is half of them) whatever the load is. The counter is one service that counts once, so the build and the analysis
  after it get the same number.
- **`processTimeout`** (`Support\ProcessTimeout`): the longest a worker may take over one job, raised to PHPStan's least
  value as `ParallelAnalyser` raises it. A dependent's runner gets it by autowiring. Each worker reports the job it takes
  in a file, and the main process watches the files while it waits (`Support\WorkerWatch`). A worker that times out ends
  the build: every worker is killed and `WorkerTimedOut`, naming the runner's label and the job, fails the run. The jobs
  are not run again, as the main process would hang on the same job.
- As in PHPStan, the time starts again with each job. The differences: a job is one file or unit, PHPStan's holds up to
  `jobSize` files; the boot of a subprocess counts as a job, while PHPStan starts to count after it; the time counts
  while the main process waits, so not during `$meanwhile`; the workers are killed, while PHPStan only closes their
  connections. A build in the main process alone has no timeout, as PHPStan's analysis in one process has none.
- **Not followed**: `jobSize` and `minimumNumberOfJobsPerProcess` size PHPStan's batches of files, while a forked worker
  takes one job at a time and the least number of jobs worth a worker differs per step (`workersFor()`); `buffer` is
  the longest message of PHPStan's connection to its workers, and results of the build go through files.

Pinned by `ParallelSettingsTest`, `BuildProcessesTest`, `WorkerWatchTest`, `ForkedRunnerTest`, `SpawnedRunnerTest` and
`SpawnedRunnerCommandLineTest`.

## Spawned workers

Where PHP cannot fork, `Support\SpawnedRunner` runs the jobs of a dependent's `Support\SpawnedJob` service in
subprocesses: PHPStan's main script with the `diagnose` command, the one command that boots the project's container and
hands it to extensions without analysing (`Support\SpawnedJobs`, a diagnose extension). PHPStan's own spawned workers
get the analysed paths of the command line as arguments of the `worker` command (`ProcessHelper::getWorkerCommand()`),
whose `CommandHelper::begin()` builds the container with them; `diagnose` takes no paths, no baseline to generate and
no editor-mode files, and PHPStan 2.4 has no `--paths-file`. A container is fully named by the arguments of
`ContainerFactory::create()`, each of them one of its parameters (`analysedPaths`, `analysedPathsFromConfig` and the
editor-mode files dynamic, the rest static), and by the environment it was built in, which `Configurator` folds into
the name of the compiled class. So:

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
  (`-d orisai_trace.spawned_jobs`, `-d orisai_trace.class_hierarchy`), not as environment variables
  ([below](#no-per-run-value-enters-the-key-of-phpstans-container)). A subprocess compiling a container of its own
  costs about 0.43 s of CPU; a first run of orisai/phpstan-ext-bench spawns 28 subprocesses.
- Jobs and results travel through files named by a digest of the share, a result as a serialized scalar or array.
- `--memory-limit` reaches the subprocesses as the main process's `memory_limit`, `--autoload-file` and `--level`
  as options of `diagnose`; `--xdebug` changes no container.
- Nothing is spawned outside PHPStan's command line, because a test's container has no main script a subprocess
  could start. Nothing is spawned in a subprocess, with `maximumNumberOfProcesses: 1`, or without `proc_open()` either.

- The jobs of a subprocess that died, one killed by a signal included, run in the main process, with a note.

Pinned by `SpawnedRunnerCommandLineTest`. In every case every job runs once in a subprocess with the main process's
parameters, class hierarchy (from its snapshot), memory limit and autoload file, and its answer is that of
`maximumNumberOfProcesses: 1`. The tmpDir holds one compiled container (two when a baseline is generated, because `diagnose`
builds its own container without the baseline), and a configuration edited after the boot sends the jobs back. Also
pinned by `SpawnedRunnerTest`.

## No per-run value enters the key of PHPStan's container

PHPStan folds the environment into the key of its compiled container, so a per-run value there makes every run's
spawned workers compile a container of their own.

- **The channel**: an ini file in a directory the main process adds to `PHP_INI_SCAN_DIR`, which PHPStan leaves out of
  the key (its own restart points it at a temporary file); a `SpawnedRunner`'s subprocesses keep `-d`. The class
  hierarchy's snapshot reaches PHPStan's workers this way ([class-hierarchy.md](class-hierarchy.md#invalidation)).
- **Only the naming process's workers read it**: the main process never reads a snapshot, neither its own nor one an
  inherited ini file names, and takes any other out of `PHP_INI_SCAN_DIR` before naming its own; a worker reads only
  its main process's.
- **A worker is a process the naming process spawned running PHPStan's worker command**: the pid of the setting is
  the parent of the process or the parent's parent (PHPStan starts a worker through a shell), and the command line is
  `worker` with the `--port` and `--identifier` options PHPStan's worker command requires; PHPStan has no container
  parameter telling a worker. Where the system tells no parent (no `posix` and no `/proc`) the command line alone
  decides. A setting of a finished run or one a nested main process inherits is read by none.
- **A snapshot directory with the path separator is not named**: `PHP_INI_SCAN_DIR` splits at it, so the workers
  build the hierarchy of their own.
- Pinned by `WorkerSnapshotSpawnTest` (forked and spawned workers: the second of two runs compiles no container, a
  stale snapshot an inherited ini file names is read by none, the workers read their main process's, PHPStan's worker
  command line, a snapshot directory with the separator) and `WorkerSnapshotBindingSpawnTest` (the processes reading
  a snapshot, directly and through a shell, of a finished run, not a worker).
