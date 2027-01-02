Maintainer documentation; the user-facing guide is ../../README.md.

# Public API

## What is public

The dependents use only the core's public API, so the core stays framework-neutral and a dependent extends it, never
the opposite way ([architecture.md](architecture.md#boundary)). The public API is every core class without
`@internal`; a method marked `@internal` on a public class is internal too.

- **Pinned in each dependent**: phpstan-nette's `tests/Architecture/TracingApiTest.php` fails on a class outside
  `OriPhpstan\Trace` depending on a core class it does not list. A new core class is internal for the dependents until
  it is added there, so a widening is always a deliberate edit of that file. A dependent lists an optional hook
  interface (`ConditionOutcomes`, `PositionEffects`) when it implements it, and a query when it starts to read it.
- **`@internal` is enforced by the dependent's architecture rule**: PHPStan's own internal-usage rules report a use
  from another root namespace only, so within `OriPhpstan\` the tag is documentation and the phpat rule is the
  enforcement.
- **Tests may read internals**: the core's unit tests (root namespace `Tests`) through an ignore in
  `tools/phpstan.neon`; a dependent's test pinning the core's internals (`SummaryBuilder`, `Ir\Node` in
  phpstan-spaghetti) is a test of internals, not API, and its PHPStan configuration ignores the internal-class use for
  that test only. No public test seam is added for them.
- **A dependent needing an answer of an internal class** gets it from a public class asking one question, which delegates
  (`Summary\ScopeReach`, `Summary\KeptItems`); a dependent baselines no reach into an internal one.

## Stability

No backward compatibility before the first release, as for every orisai PHPStan package: an option, a class, a method
or a behaviour is removed or renamed outright, without an alias or a deprecated no-op.

## Names and options

- **The core's keys are `orisai.trace.*`**: services, tags, options, result-cache meta keys, the `traceDump` rule
  identifier and the store directories (`%tmpDir%/orisai-trace/…`). A dependent has keys of its own
  (`orisai.nette.*`, `orisai.spaghetti.*`).
- **A package's PHPDoc tags are prefixed `orisai-<package>-`** like its keys (the core's
  `@orisai-trace-model-overrides`), each with one spelling: PHPStan reports a `@phpstan-*` tag outside its own list as
  unknown, and a prefix of the package's own collides neither with a future standard tag nor with another package's. Every tag is checked where it is written: its
  name, its place and its operands.
- **The model words and `dumpTrace()`** live in `OriPhpstan\Trace\Model` and `OriPhpstan\Trace\Testing`.
- **The core validates its own options** (`TraceConfiguration`), never through a dependent's configuration class.
- **The first-party code and the project type** are no options of the core: the paths given to PHPStan and PHPStan's
  `projectType` ([architecture.md](architecture.md#configuration)).

## `PathState`'s ids

`PathState`'s string ids are public: every domain encodes them, and a facade over them would be a rewrite of every
domain. The `@` prefix is the core's namespace (`ValueId`); a domain names its own objects by any string without it,
under a prefix of its own (the component tree's `cmp:`).

## The public types by area

Why each is public where it is not obvious; the signatures are the code's, the semantics [semantics.md](semantics.md).

### Contracts and services a dependent implements or injects

- `CallableTarget`: the `HandlerArguments` contract hands it (`HandlerArguments::of(CallableTarget $handler, …)`), and
  phpstan-nette's `Forms\Tracing\FiredHandlerArguments` implements it.
- `HandlerArguments`, `TraceRecorder`: contracts of the composer.
- `Includes\IncludeResolver`, `IncludeSite`, `IncludeAnswer`, `IncludeReach`: the include contract
  ([tracing.md](tracing.md#includes)); phpstan-nette's `Component\Tracing\AttachmentTraceHooks` and phpstan-spaghetti
  use them.
- `Debug\TraceLabeller`: the dump's label contract, implemented by phpstan-nette's `ComponentTreeTraceLabeller` and
  `FormsTraceLabeller`.
- `Debug\TraceDomain`, `Debug\DumpedTrace`: the contract of a domain running its own trace for a dump, implemented by
  phpstan-nette's `FormsTraceDomain`.
- `Model\BodyModelRegistry`: phpstan-nette's `Component\Tracing\ModelledMembers` asks it which members are modelled,
  which is the registry's purpose.
- `Model\FileBodyModels`, `Model\ModelVocabulary`, `Parse\*`, `VendorBoundary`: services and user-facing names.
- The whole of `Support` (`OpenQuestions`, `QuestionMemo`, `ForkedRunner`, the salts, stores and file readers the
  dependents share) but its classes marked `@internal`.
- `Support\InferenceInputs` (`parameters()`, `files()`, `definitions()`, `extensions()`, `classFiles()`,
  `classesTagged()`), `Support\RecordedDependencies` (`record()`, `unchanged()`, `union()`, `reset()`),
  `Support\ExtensionReads`, `Support\FileRecords` and `Support\InstalledPackages`: what a dependent's salt and kept
  walks depend on ([declaration-dependencies.md](declaration-dependencies.md)); services `orisai.trace.inferenceInputs`,
  `orisai.trace.fileRecords` and `orisai.trace.installedPackages`.
- `Support\AbsentSymbols`, `Support\NamedSymbols`, `Support\DeclarationReads`: what code names and does not exist and the
  files its declarations read a value of, dependencies of every answer read from it
  ([declaration-dependencies.md](declaration-dependencies.md#what-is-outside-the-file)); services
  `orisai.trace.absentSymbols` and `orisai.trace.declarationReads`.
- `Support\SpawnedRunner`, `Support\SpawnedJob`: `ForkedRunner`'s sibling where the process cannot fork, subprocesses
  booting the configuration that run a job service of the dependent's (phpstan-nette's `PreAnalysisFactsJob`,
  [architecture.md](architecture.md#spawned-workers)). `SpawnedJobs`, their entry point, `SpawnedContainer`, the main
  process's container a subprocess builds again, `BuildProcesses`, the process count both runners share, and
  `WorkerWatch`, how both wait for their workers, are internal.
- `Support\WrittenTags`, `Support\WrittenTag`: the PHPDoc tags of a package's prefix as written, each opening a line of
  a doc comment, with the declaration whose docblock it is in, for the rules checking a tag where it is written.
- `Support\PackageTag`, `Support\UsableTag`, `Support\TagDefinition`, `Support\TagRegistry`, `Support\TagViolation`: what a package says of its
  own PHPDoc tags, and the check of a name, a place and a repetition every one of them gets ([phpdoc-tags.md](phpdoc-tags.md#the-packages-own-tags)).
- `Support\PhpDocTags`: the names of the standard PHPDoc tags, prefixed ones included, in the order PHPStan prefers them
  ([phpdoc-tags.md](phpdoc-tags.md)).
- `Support\SentText`: what a worker hands the main process through PHPStan (collected data, keys of value dependencies)
  is `encode()`d there and `decode()`d where it is read, as PHPStan's JSON leaves out the bytes that are not valid UTF-8;
  a message shows such a byte as `\xE8` (`readable()`), the same with any number of processes, or lacks it as
  what a worker reports does (`printable()`).
- `Support\FilePaths`: paths compared and named alike on every operating system, over PHPStan's own normalization: the name
  relative to a directory, which findings and stores hold with slashes, and the absolute one PHPStan analyses a file by.
- `Support\ProcessTimeout`, `Support\WorkerTimedOut`: PHPStan's `parallel.processTimeout` for both runners, autowired
  into a dependent's, and the error of a worker exceeding it
  ([architecture.md](architecture.md#the-parallel-settings-of-phpstan)).

### The facts of a body

- The variable effects: `Facts\{VariableEffects, VariableEffect, Point, Reason, Tier}`, `VariableEffects::of($body)`
  (the effects per point, on a name, of statements, the nested closures' effects; a property hook too) and
  `VariableEffects::ofStatements()` (a file's top level, `VariableEffects::STATEMENTS_NAME`). `of()` takes the analysed
  PHP version (`PHP_VERSION_ID` format) as an optional second argument; `annotations()` and `globals()` list the doc
  tags naming a variable and the effects on global variables. `VariableEffects::forget()` drops the facts kept on a
  tree's nodes, for a consumer dropping a tree it parsed ([architecture.md](architecture.md#memory-without-the-cycle-collector)).
- What an effect acts on: `Facts\{Place, PlaceStep}` (`VariableEffect::getPlace()`).
- The function-likes a body declares: `Facts\Declaration` (`VariableEffects::declarations()`, `declarationsAt()`,
  computed on demand; `Declaration::IN_*`, `getConstantExpression()` for the closures of constant expressions).
- The call sites: `Facts\Call` (`VariableEffects::calls()`: names, function candidates, arguments;
  `VariableEffects::callOf()`: the site of a call node).
- How a call takes an argument by its callee's declaration: `Dispatch\ArgumentPassing` (`declared()`: by reference,
  by value, or null for a callee it does not know; `byReference()`, unknown as by reference; `parameter()`: the
  declaration and the name of the one parameter taking the argument; `callee()`: the declaration the call runs). It
  takes the class whose code makes the call, null in a function or a script's top level, and tells the file of each
  declaration read.
- The body of a declaration: `Summary\MethodSummaries::bodyOf()` (service `orisai.trace.methodSummaries`), the file
  and the node it is written as, a trait method's in the trait's file, null without a body.
- How a statement reaches the locals without naming them: `Summary\ScopeReach::of($stmt)` (`reachesEveryLocal()`,
  `includesFile()`), as the composer reads it for `exposed()` ([tracing.md](tracing.md#scope-access)); what an include
  reaches is `Includes\IncludeReach`'s.
- Whether the trace keeps the array literal an assignment writes by key, so its objects stay in sight:
  `Summary\KeptItems::ofAssignment($assign, $body)`, `$body` the node of the frame evaluating it
  ([tracing.md](tracing.md#identity)).
- The control flow: `Facts\{ControlFlow, ReachingWrites, ReachingWrite, StoppingPoint}` (`VariableEffects::flow()`).
- What a consumer knows a call or include does: `Facts\Assumptions` (given to the flow queries; `withCall()`,
  `withCallEffects()`, `withCatches()`, `callEffectAt()`, `catchResolver()`, `calls()`; immutable, the answers memoised
  per object, and held by the answers of one body, so its nodes must be that body's), with `Facts\{CallEffect,
  CallEffects, CallPayload, ThrownClass}` and the catch contract `Facts\{CatchResolver, PhpstanCatchResolver}`.
- The structure: `Facts\{Structure, StatementPosition}` (`VariableEffects::structure()`: the statement lists holding a
  node, earlier siblings, the loop, try and closure around).
- The identity facts: `Facts\{ObjectFacts, LocalObject, ObjectEvent, HeldObjects, ObjectChange}`
  (`VariableEffects::objects()`, `ScopeFacts::objects()`).

### The scope tier and the scope pass

- `Facts\{ScopeFacts, ScopeFeed, CallScope, ArgumentScope}` (`VariableEffects::scope()`: what a consumer's PHPStan walk
  feeds per call, condition and loop, and the scope-tier effects and flow). A query taking `?bool
  $phpDocTypesAsCertain` reads null as the project's `treatPhpDocTypesAsCertain` the feed was configured with.
- `Facts\{ScopePass, ScopeWalk, ScopeWalks, NodeScopeWalk, ScopeStage}`: the scope pass, also for a body PHPStan is not
  analysing (`ScopeWalks::ofBody()`, `ofFile()`); `ScopeFeed::completeFile()` completes a file's top level.
- The services `orisai.trace.scopeFeed`, `orisai.trace.scopePass` and `orisai.trace.scopeWalks` are autowired: a
  dependent injects the one feed by name as it does the other core services (`feed: @orisai.trace.scopeFeed`, like
  `questions: @orisai.trace.openQuestions`) or by a constructor parameter of an autowired service, instead of
  constructing its own. A test without the container may still construct it: its constructor takes the reflection
  provider and PHPStan's container.
- `Facts\WriteBackAdapter`, the one reader of PHPStan's `VariableAssignNode`, is internal.

### The composer and its hooks

- `Compose\TraceHooks` and the optional hook interfaces a domain's hooks may implement: `Compose\TerminatingOperations`,
  `Compose\ConditionOutcomes`, `Compose\PositionEffects`. Hooks not implementing an optional interface see no change of
  the paths.
- `TraceHooks::leaf()` is asked once per statement, at its end; a domain implementing `PositionEffects` is told a split
  statement's calls and assignments where they run and the statement at its end in `splitLeaf()` instead of `leaf()`.
- `TraceHooks::iteratedItems()`: the items of each array a foreach may iterate (null when unknown,
  [tracing.md](tracing.md#identity)); `Frame::withBoundLocals()` takes null for a local bound to nothing.
- `Compose\PathState` (`withFieldReplaced()`, `MUST`) and `Compose\Values` (`OBJECTS`, `created()`, `handedOut()`,
  `handedObjects()`, `assigned()` and `assignment()` with an optional `?ReflectionProvider`, without which every store
  adds): the heap a domain reads and writes.
- `Compose\Composer::followImplementations(?Hierarchy\Finality)`, `getValueDependencies()`, `MAX_IMPLEMENTATIONS`: the
  join of an abstract method's implementations in a closed project, opt-in.
- `Ir\Leaf` (`mayThrow()`, `getAsserted()`, `isSplit()`, `getCompleted()`), `Ir\CallSite` (`inSplitLeaf()`): what a
  domain reads of a program. A consumer reading the IR (`SummaryBuilder` output) meets internal nodes (`Ir\Operation`,
  `Ir\Assignment`) in `Leaf`-free positions of a program and skips what it does not know.

### The class hierarchy

- `Hierarchy\Finality` (service `orisai.trace.finality`, autowired), `Hierarchy\FinalityAnswer`,
  `Hierarchy\ClassHierarchy`, `Hierarchy\HierarchyAnswer` (its constructor internal), and
  `Hierarchy\ClassHierarchyValueExtension`, the value extension a dependent's persisted store records as a dependency
  ([class-hierarchy.md](class-hierarchy.md#what-the-dependents-read)). `ClassHierarchy::prepare()` is the meta
  extension's.
- `ScopeFeed` takes an optional `Finality`; `Finality::countsTestDoubles()` and `Support\TestCode::paths()` give the
  dependents the option and the test paths.
- Internal: `DeclarationScanner`, `ScannedFiles`, `HierarchyFactsStore`, `ScannedFacts`, `ClassHierarchyMetaExtension`, and
  `ClassHierarchy::reference()`, `WORKER_SETTING`, `scanDirectories()` (the snapshot named to the workers,
  [architecture.md](architecture.md#no-per-run-value-enters-the-key-of-phpstans-container)).
