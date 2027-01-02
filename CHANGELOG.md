# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](http://keepachangelog.com/en/1.0.0/)
and this project adheres to [Semantic Versioning](http://semver.org/spec/v2.0.0.html).

## [Unreleased](https://github.com/orisai/phpstan-trace/compare/...v1.x)

### Added

- Path-sensitive, interprocedural tracing of method bodies, functions and file-level scripts (`Compose\Composer`),
  with the hooks through which an extension says what matters for its domain (`Compose\TraceHooks`,
  `Compose\ConditionOutcomes`, `Compose\PositionEffects`)
- Method summaries (`Summary\MethodSummaries`), one shared rich parse per file (`Parse\SharedRichParser`), body models
  (`Model\BodyModels`; `@orisai-trace-model-overrides` makes a model run for an overriding method too, reported where no model reads it or
  nothing overrides the method, twice on one method or with an operand, as is an unknown `@orisai-trace-*` tag:
  `orisai.trace.misplacedTag`, `orisai.trace.duplicateTag`, `orisai.trace.invalidTag`, `orisai.trace.unknownTag`), include
  resolvers (`Includes\IncludeResolver`) and the debugging function `OriPhpstan\Trace\Testing\dumpTrace()`, which
  reads a domain's own trace where the domain runs one for it (`Debug\TraceDomain`, tag `orisai.trace.traceDomain`)
- Facts of a body: variable effects (`Facts\VariableEffects`), control flow (`Facts\ControlFlow`), statement structure
  (`Facts\Structure`) and object identity (`Facts\ObjectFacts`), with what a consumer knows of a call entering as
  `Facts\Assumptions` and `Facts\CallEffect`
- The scope tier of the facts from PHPStan's walk (`Facts\ScopeFacts`, `Facts\ScopeFeed`, `Facts\ScopePass`,
  `Facts\ScopeWalks`), including PHPStan's purity and listed side effects as call defaults
- The class hierarchy of the scanned code (`Hierarchy\ClassHierarchy`) and effective finality in closed projects
  (`Hierarchy\Finality`), tracked as per-class value dependencies
- Support for the dependents' stores: configuration salt and its inputs, recorded dependencies (by what a file
  declares where nothing read a body of it, by its code without its layout where the answer names no line of it), what
  code names and does not exist (`Support\AbsentSymbols`), text sent from PHPStan's workers whole although it is not
  valid UTF-8 (`Support\SentText`), file
  hashes, token facts, open questions, a forked runner and a spawned one where the process cannot fork, both following
  PHPStan's
  `parallel.maximumNumberOfProcesses`, `parallel.loadLimit` and `parallel.processTimeout`
- A class, function or constant added where a declaration names it analyses the files using that declaration again,
  also when the declaration was resolved before the analysis
- PHPStan's editor mode (`--tmp-file`, `--instead-of`): the temporary copy is read instead of its file, which keeps
  its name, and no kept answer read from it reaches a run without it (`Support\FileReplacement`)
- Windows: paths with drives and backslashes, in the names of files and packages and in `additionalTestPaths` (`Support\FilePaths`)
- The order in which PHPStan prefers prefixed PHPDoc tags, for code reading a tag from the text (`Support\PhpDocTags`)
- One definition of each PHPDoc tag of a package, checked for its name, its place and its repetition
  (`Support\TagRegistry`), with the finding on one that nothing uses (`Support\UsableTag`)
- Options under `orisai.trace`: `additionalTestPaths`, `traceModelledBodies`, `countTestDoubles`; the project
  type is PHPStan's `projectType`

### Internal

- A cold run tokenises each scanned file once, in forked workers, for the class hierarchy and the token facts; the
  hierarchy is built before the workers of the pre-analysis are forked, a worker decodes only the class-likes it is
  asked about, and a run whose scanned files did not change opens the kept index
- The shared parse keeps 32 files nobody retains, more while they are small, and the configuration's salt is computed
  before the workers of the pre-analysis are forked
- `Support\StoreDirectory` creates a store's directory several processes may be creating at once; on PHP 7.4 the store
  or the lock of a process losing that race was silently left out
- `Support\ComputedOnce` lets the processes of a run compute a value shared on the disk once
- `Support\StoreDirectory::change()` runs the change of a store under its lock: the token and hierarchy facts keep what
  another process wrote meanwhile
- Reaching writes are solved over the blocks changing the variable only, so a script of thousands of statements takes
  a second and megabytes instead of a minute and gigabytes; variables the same writes reach share one answer, and a
  flow keeps a bounded number of them
- Traces of one process share what callees declare, a statement's facts and the keys of a path
- A remembered declared class records its read files as one shared list, so a long script whose locals only its scope
  types does not replay every included file for each expression
- `make tests` loads the turbo extension, where PHPStan ships it, by ini instead of PHPStan's restart
  (`tools/tests/run.php`); a failed run keeps its complete output in `var/tests/failed`
- `make coverage` records every PHP process of the tests, the workers `ForkedRunner` forks included; the weekly
  `Coverage` workflow and `make coverage-check` fail on uncovered code of `src/` that is neither marked untestable nor
  in the backlog `tools/coverage/gaps.json` ([coverage-gaps.md](docs/internals/coverage-gaps.md)); CI fails on a
  backlog that grows (`make coverage-shrink`)
- `make gates` records the results of every CI check per tree, the tests of every dependency profile in the local
  set too ([gates.md](docs/internals/gates.md))
- `make text` checks comments and docs against mechanical text rules, with a baseline that only shrinks; CI runs it on
  every push ([text-rules.md](docs/internals/text-rules.md))
- The development tools require their newest version that installs on every profile's PHP
