# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](http://keepachangelog.com/en/1.0.0/)
and this project adheres to [Semantic Versioning](http://semver.org/spec/v2.0.0.html).

## [Unreleased](https://github.com/orisai/phpstan-trace/compare/...v1.x)

### Added

- The tracing core extracted from orisai/phpstan-nette with its history: a path-sensitive, interprocedural walk over
  method bodies, functions and file-level scripts (`Compose\Composer`; a clone is an object of its own with its
  fields copied; the effects within a statement run in PHP's order, a clone, include, assignment, `throw` or `exit`
  where it is evaluated, the test of each element or property `isset()`, `empty()`, `??` and `??=` reach through
  (`offsetExists()`, `__isset()`, a get hook) before its read (`offsetGet()`, `__get()`) on the paths it held on, and
  `unset()` of a property running `__unset()`; a loop's condition, decided by the hooks per path, is evaluated again
  after each run of its body, `continue` included, and leaves on it false, a `for` loop's step expressions before it;
  a foreach whose body leaves early nowhere and writes no loop variable runs its body once per item of an array literal
  in its head or of each array the hooks know the iterated expression to be (`TraceHooks::iteratedItems()`), its
  variables, a destructured one too, bound to the item's key and value, a key written again run once with the later
  value;
  a catch is entered from the paths before and after each position of its try that may throw, those of the bodies
  entered from the try included, with its variable bound; in a closed project a call of an abstract method runs the
  join of the implementations the class hierarchy knows, `Composer::followImplementations()`, its value dependencies
  `Composer::getValueDependencies()`; a store into a declared property of one object the trace knows and no unread
  code was handed replaces what the field held, `$this`'s fields kept per path but those whose read the domain
  answers (`TraceHooks::value()`), a reference certain on every path
  replaced with its variable) with the
  hooks through which an extension says what matters for its domain (`Compose\TraceHooks`; what it learns from the
  outcome a condition had where code is entered on it, `Compose\ConditionOutcomes`; the calls and assignments of a
  statement where they run, `Compose\PositionEffects`), summaries per body
  (`Summary\MethodSummaries`), one rich parse per file shared by the extensions (`Parse\SharedRichParser`), body
  models replacing the trace of a body (`Model\BodyModels`, `OriPhpstan\Trace\Model\{maybe, anyName, unread}`),
  include resolvers (`Includes\IncludeResolver`), the debugging function `OriPhpstan\Trace\Testing\dumpTrace()` (rule
  identifier `orisai.trace.traceDump`), and the support of the stores: the configuration salt, file hashes, token
  facts, open questions, a forked runner and, where the process cannot fork, a spawned one whose subprocesses boot the
  main process's container whatever its command line names (paths, a baseline generated, editor mode) and refuse
  another
- Options under `orisai.trace`: `testPaths`, `traceModelledBodies`, `buildWorkers`,
  `countTestDoubles` (test doubles, generated and hand-written, count as subclasses by default); whether the code is a project or a library is PHPStan's `projectType` (`closed` a project, `open`
  a library)
- The class hierarchy of the scanned code, built in every project type (`Hierarchy\ClassHierarchy`): every class-like of the configured paths,
  `scanFiles`, `scanDirectories` and the test paths but the files PHPStan excludes from scanning (`excludePaths`
  `analyseAndScan` or the flat list; a file excluded from analysis only stays), anonymous classes included, with its
  parent, interfaces, traits, declared methods and constants, the literal `class_alias()` pairs (an `eval()`, a
  `class_alias()` of names it cannot read and code that cannot run, `if (false)` or after a top-level `return`, are not
  read; an alias answers as its original, `Finality::canonicalName()`, the resolution of a name a value dependency of
  its own, `Finality::aliasDependency()`), and the test doubles test code
  creates (PHPUnit, Mockery, Prophecy) or declares; built before analysis, cached per file by content hash, tracked
  per class as a value dependency (`Hierarchy\ClassHierarchyValueExtension`), handed to the workers in a snapshot
  named by its inputs and kept while they do not change (named to PHPStan's spawned workers in an ini file of
  `PHP_INI_SCAN_DIR`, which PHPStan keeps out of its container's key, so a worker loads the main process's container
  instead of compiling one per run, and read only by a worker its main process spawned); the decision whether a class, a method
  or a constant is effectively final (`Hierarchy\Finality`, service `orisai.trace.finality`): by keyword, or in a
  closed project no scanned subclass (overriding the method, redeclaring the constant; for an abstract class its
  subclasses, for an interface its implementations) and, when test doubles count, no test double; evidence of a
  subclass answers the same in an open project, whose absence of evidence is read as written
  (`Finality::isClosedProject()`); what the
  dependents read of a class's subclasses (`Finality::hierarchyOf()`, `writersOf()`): the concrete ones with their
  files, the methods and constants each declares, whether constructing one runs the class's constructor, which may
  write a property and which access it at all (`accessorsOf()`), each with a per-class value dependency; the scope tier binds the
  listed side effects of a method no subclass of a closed project overrides (reason `sideEffectsClosedProject`)
- The effects of a body on its local variables (`Facts\VariableEffects`): per point in evaluation order, each read,
  guarded read, write, update, unset, reference bind, write through an offset or property, may-write and exposure with a
  tier and a reason, computed once per body node from the syntax; the place each acts on, the effects on global
  variables, stores into places no local holds, the doc tags naming a variable, the function-likes the body declares
  (computed on demand, property hooks included), the call sites with their names and arguments, doc tags wherever the
  body carries them, and scope access by name per analysed PHP version
- The control flow of a body (`Facts\ControlFlow`): reaching writes (with the modifications through offsets on
  request, the only base write among them certain), at a point, at the body's exit and at each stopping point, whether
  one point reaches another, ran before it or runs at all, whether a variable changed between two points, and how the
  body ends; in a try every position may throw but those of a statement no operand makes throw (a plain variable
  assigned a literal, bound by reference, unset, global, static); what a consumer knows a call or include writes enters as
  `Facts\Assumptions`
- The scope tier of a body's facts (`Facts\ScopeFacts`), fed from a PHPStan walk a consumer runs (`Facts\ScopeFeed`,
  service `orisai.trace.scopeFeed`, injectable by name or type): by-reference arguments resolved by their parameters
  (how each is passed, where its out type comes from, whether PHPStan wrote it back; a variable passed by reference is
  defined after the call), calls that never return as stopping points (each exits or throws any class), the arms of conditions PHPStan decides (by
  native types, or by PHPDoc types too on request) and loops it knows run at least once or never, and whether the walk
  of the body is complete; a scope pass (`Facts\ScopePass`, service `orisai.trace.scopePass`) feeding a body's whole
  scope tier, its closures included, from a walk its caller provides and completing it, or staging what the walk fed
  until the caller keeps it while the caller observes the same walk; the walk of a method, function or file top level
  PHPStan is not analysing, a trait's method for a class using it (`Facts\ScopeWalks`, service
  `orisai.trace.scopeWalks`), handing back the files and classes it depended on; a trait method's tier per using class
  besides their join (`ScopeFacts::inContext()`); a file's top level as one set of facts its consumers share
  (`VariableEffects::ofStatements()`) and the function-likes holding a position of it (`declarationsAt()`)
- The statements holding a node of a body (`Facts\Structure`: the statement lists and indexes from the body to it,
  earlier siblings, the loop, try and closure around it) and the closures of constant expressions as declarations
- The objects a body names (`Facts\ObjectFacts`): which objects each variable, property and array element may hold at a
  point with tiers, must- and may-aliases, the modifications through any alias, method calls, arguments, escapes and
  returns, whether a place holds the same unmodified object between two points, every way of cloning (a clone is an
  object of its own, PHP 8.5's clone-with, withers, discarded copies); what a domain says a call does enters as a
  `Facts\CallEffect` through `Facts\Assumptions` (`Facts\CallEffects`), with PHPStan's purity, immutability, `$this`
  returns and the side effects it lists of a callee the call binds as the scope tier's defaults
- Operations a consumer states as never completing end the path in the flow (`Facts\CallEffect::terminating()`,
  `exiting()`, `throwing()` of several classes, each thrown exactly or with its subclasses, `Facts\ThrownClass`): an
  exit reaches no catch and no `finally`, a throw the catches its classes may be taken by, decided by a consumer's
  `Facts\CatchResolver` or at the scope tier by PHPStan's classes; the composer's catches decided the same way
  (`Compose\TerminatingOperations`); a call the composer knows never returns leaves by an exit or by a throw

### Internal

- Tests: `make tests` loads the turbo extension, where PHPStan ships it, by ini instead of PHPStan's restart
  (`tools/tests/run.php`)
- Code coverage (`make coverage`, `tools/coverage/`) records every PHP process of the tests with pcov (or turbocov),
  spawned PHPStan processes, their workers and the core's `diagnose` subprocesses included, merged over the CI
  profiles; `make coverage-gaps` (CI's job `Coverage gaps`) fails on uncovered code of `src/` that
  `tools/coverage/gaps.json` does not justify, the baseline of the existing gaps only shrinking
  ([coverage-gaps.md](docs/internals/coverage-gaps.md)); `make coverage-report` writes the clover CI uploads to Coveralls
  and an HTML report
