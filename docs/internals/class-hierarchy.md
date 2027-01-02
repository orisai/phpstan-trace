Maintainer documentation; the user-facing guide is ../../README.md.

# The class hierarchy of the scanned code

The index of the scanned code's class-likes, and the answer of `Hierarchy\Finality` to whether a class, a method or a
constant may be overridden. It is the core's, so every dependent reads one index. In a `closed` project "no scanned
subclass of X (overriding m)" is equivalent to `final`; the optimistic sites of the dependents are conservative for an
open project and for an extended class.

The index is built in every project type: an answer resting on evidence (a scanned subclass, a counted double) is the
same in an open project as in a closed one, as evidence found in the project always counts. Only the absence of
evidence differs: where a closed project answers `final` from it (CLOSED, CLOSED_TESTS_UNCOUNTED), an open one answers
OPEN (`LIBRARY`), read as written by the dependents, as a library's users may extend any class.
`Finality::isClosedProject()` tells the dependents which reading applies.

## What it holds

Per class-like (`Hierarchy\DeclarationScanner`, a token scan, no parser): the kind (class, interface, trait, enum), the
name (null for an anonymous class), the parent, the interfaces (or the parents of an interface), the used traits, the
declared methods (name, visibility, `final`, `abstract`, `static`), the trait adaptations (`m as alias`,
`T::m as protected alias`, `m as protected;`, `m as final;`), the declared constants (name, visibility, `final`), the properties its body may write and access (below), `final`, `abstract`, whether the declaration is conditional (inside a function, an `if` or any other block but a
namespace), its line, and for a class with a constructor whether it calls `parent::__construct()`.

Per file besides: the literal `class_alias('A', 'B')` / `class_alias(A::class, B::class)` pairs and the test doubles
(below). An `eval` and a `class_alias()` with an argument it cannot read are not read
([below](#what-the-index-does-not-read)).

`Hierarchy\ClassHierarchy` joins the files: for a class, its production subclasses and its test-declared subclasses,
direct and transitive (through aliases, anonymous classes included), the generated doubles of it or of a subclass, the
unknown doubles. `Hierarchy\HierarchyAnswer` answers "is X extended", "the subclasses of X", "does a subclass override
m" (`getOverriders(m)`: the subclasses declaring m, or using a trait the index does not know), "does a subclass
redeclare constant c" (`getRedeclarers(c)`, the same with constants, a trait's constants included), "is X declared
once".

### What the dependents read

`Finality::hierarchyOf($class, $consumerFile, $scope)` hands a dependent the `HierarchyAnswer` of a class in either
project type (null for a final class, an enum, a trait, a class not declared once in the scanned set), its dependency
tracked on the scope:
- **the subclasses with their files**: `getSubclasses()` (counted ones), `getConcreteSubclasses()` (no abstract class,
  interface or trait: those of which an object exists, anonymous classes and enums included); each entry's `file`,
  `line`, `kind`, `abstract`, `parent`;
- **what each declares**: an entry's `methods` (lowercase name => name, visibility, `final`, `abstract`, `static`) and
  `constants` (name => visibility, `final`), its known traits' included, `foreignTraits` the unknown ones (which may
  declare anything); an adaptation applies to a known trait's method: an alias is the method under the new name, both
  keep its flags and take the visibility and `final` the adaptation states, and an alias of a method the index does not
  know is a public method without flags; `getDeclaration()` is the class's own entry;
- **constructors**: an entry's `runsConstructor`, whether constructing it runs the asked class's constructor: every
  constructor between calls `parent::__construct()` somewhere in its body (syntactically; a call under a condition
  counts as a call), an absent one inherits, a constructor from a trait (known or not) counts as skipping it;
  `getConstructorSkippers()` lists the others, `getConstructorSkippingDoubles()` the generated doubles that may skip it
  (all but PHPUnit's `createTestProxy()`);
- **property writes**: `Finality::writersOf($class, $property, $consumerFile, $scope)` (`HierarchyAnswer::getWriters()`):
  the counted subclasses whose body may write the property, by name. "May write", syntactically: `->p` or `::$p`
  assigned (any assignment operator, through offsets too), incremented or decremented, after `&`, a `foreach` target,
  inside a destructuring (`[...] =`, `list(...)`, `as [...]`; a `[...]` after `=>` counts too, which also takes an array
  literal's elements), or a bare argument of a call, `unset()` included (a by-reference parameter may write it). Any
  receiver counts (another object of the class too), so does a class declared inside the body; a dynamic name (`->$n`,
  `->{...}`) writes `*`, which counts for every property; a trait the index does not know may write anything.
  Not seen: a write through a reference taken elsewhere, `Closure::bind()`, reflection; a property written by a
  `__set()` is not a declared property's write.
- **property accesses**: `Finality::accessorsOf($class, $property, $consumerFile, $scope)`
  (`HierarchyAnswer::getAccessors()`): the counted subclasses whose body accesses the property at all, read or
  written: every `->p`, `?->p` or `::$p` that is no method call (`->p(`), a write included. A subclass may change what
  a property holds without writing it (`$this->form->addText('x')` reads `form`). `*` (a dynamic name) and a trait the
  index does not know count for every property, as for the writes; a generated double has no code of the project and
  accesses nothing. Tracked under the writes key (`dependency($class, $file, true)`), so a body edit adding an access
  moves only that digest.

### What the index does not read

An `eval` and a `class_alias()` with an argument the scan cannot read (not a string literal or `X::class`, or naming
more than one class) are skipped by `DeclarationScanner`, in every project type: a class declared through either is
not in the index, as one in an excluded file is not, and every class keeps its answer. Both are rare in the code the
dependents ask about (`eval` almost never appears in components), while counting them as making the index incomplete
would let one `eval` anywhere in the scanned code, a test's included, turn every closed project's widening off. A
readable `class_alias('A', 'B')` is read: `B` names `A`, so a class extending `B` is a subclass of `A` (and of `B`), the
answers about either name are the same.

Nothing makes the index incomplete for every class. What is not known, per class:
- a class not declared exactly once, at the file PHPStan reflects, in the scanned set (vendor, two declarations, a
  class only an `eval` or an excluded file declares): OPEN (`NOT_SCANNED`), `hierarchyOf()` null;
- a trait the index does not know, used by a subclass: the subclass may declare any method or constant and write any
  property (`foreignTraits`);
- a test double of a class the scan cannot read, when doubles count: every class OPEN (`UNKNOWN_DOUBLES`);
- code outside the scanned set (vendor, an excluded file, tests outside the test paths): not seen, the user's to answer
  for ([below](#excludepaths)).

### Declarations that never run, and aliases

The pattern of nette's compatibility files (and of any library renaming a class):

```php
class_alias(NewName::class, OldName::class);
if (false) {
	/** @deprecated use NewName */
	class OldName extends NewName {}
}
```

At runtime `OldName` is `NewName`; the declaration never runs, it only tells IDEs and PHPStan the old name. Read as a
subclass, the dead declaration would make `NewName` extended (a body declaring a method an overrider, a constant a
redeclarer), so a closed project would never read `NewName` as final, and many findings would be widened at random. An
alias is not `extends` and may answer differently from a subclass, but it is the one reading matching the runtime:

- **Code that cannot run is not read** (`DeclarationScanner`): the block of `if (false)` / `if (0)` (`FALSE`, `\false`;
  the brace form, not `if (false):`; an `elseif`/`else` of it is read), and everything after a `return`, `exit` or
  `die` that starts a statement at the top level of the file (of a namespace block too: it ends the file). Nothing in
  it counts: no class, alias or double. A conditional `exit` (`$ok or exit;`, `if ($x) return;`) is not such a stop.
- **A dead declaration without an alias is no class**: it never exists at runtime;
  a class only it declares is not declared in the scanned set (`NOT_SCANNED`). `Finality::declaredIn($file)` lists the
  named class-likes a file declares in code that may run (null for a file the index did not read), so a dependent
  reading declarations from the syntax tree (phpstan-nette's `DeclaredHierarchy`) drops the others; the file's own
  content decides it, so it needs no dependency beyond the file.
- **An alias is its original everywhere**: a class extending `OldName` is a subclass of `NewName`, the answers about
  `OldName` are `NewName`'s (`HierarchyAnswer` of either name; the dead declaration's methods, constants, constructor
  and writes count nowhere). `ClassHierarchy::canonicalName()` / `Finality::canonicalName()` resolve a name to the
  original of its literal `class_alias()` (through aliases of aliases), spelled as the alias call spells it; `Finality`
  answers a reflection of the alias (PHPStan may reflect the dead declaration) by the original's reflection, while the
  value dependency stays on the asked name (its digest moves with the original's and when the alias appears or goes).
  Editing the dead body moves no digest.
- **The resolution is a dependency of its own**: a dependent keying its own answers by the
  resolved name (phpstan-nette's class-keyed lookups) reads the alias table, not a class's hierarchy, so
  `Finality::canonicalName($name, $scope)` and `canonicalClass($class, $scope)` track the key `lowercase name` +
  `Finality::ALIASES` on the scope, and `Finality::aliasDependency($name)` names it for a store without one. Its value
  (`ClassHierarchy::aliasDigest()`) is the chain of names the asked one resolves through, as spelled, and the aliases
  of the original it ends at: it moves when an alias for or of the name appears or goes, in any scanned file, and
  nowhere else (a dead declaration's body, an unrelated alias, a subclass). Pinned:
  `ClassHierarchyTest::testTheAliasDigestMovesWhenAnAliasForOrOfTheNameAppearsOrGoes`; phpstan-nette's
  `AliasResolutionInvalidationTest`.

Pinned: `DeclarationScannerTest::testCodeThatCannotRunIsNotRead`,
`testABracedNamespaceEndsAtItsTopLevelExit`, `ClassHierarchyTest::testADeclarationThatNeverRunsBesideAnAliasIsTheOriginal`
(alias and dead declaration in the original's file and in another), `testADeclarationThatNeverRunsIsNoClass`,
`FinalityTest` (`Renamed` / `RenamedOld`).

## The scanned set (`Hierarchy\ScannedFiles`)

The union of the paths given to PHPStan (`GivenPaths`), `scanFiles`, `scanDirectories` and the test paths of `Support\TestCode`
(`orisai.trace.testPaths`, or composer's `autoload-dev`, and `additionalTestPaths`), minus what PHPStan does not scan (PHPStan ignores excluded
paths completely, so the index does too), with these exceptions:
- never vendor: a directory holding `composer/installed.php` or `composer/installed.json` is skipped with everything
  below it, and a listed file below such a directory is skipped;
- never PHPStan's `tmpDir`;
- a symlinked directory is not followed (a loop would never end; the target is scanned when it is listed itself);
- files of a directory count by PHPStan's `fileExtensions`; a listed file counts whatever its extension.

### `excludePaths`

The exclusion is PHPStan's own predicate: the service `fileExcluderScan` (`FileExcluderFactory::createScanFileExcluder()`,
the matcher PHPStan's directory scan of `paths` and `scanDirectories` applies through `fileFinderScan`). Neither the
service nor `FileExcluder::isExcludedFromAnalysing()` is `@api`; the one call is in `ScannedFiles::walk()`, listed in
[phpstan-2.4.md](phpstan-2.4.md#internal-phpstan-symbols-the-core-uses). phpstan-nette already takes `fileExcluderAnalyse` and
`fileFinderAnalyse` by name. The rule, per form:

| Form | PHPStan | The index |
|---|---|---|
| `analyseAndScan` | neither analysed nor scanned for symbols | a file of a walked directory it matches is not in the index |
| the legacy flat list `excludePaths: [...]` | read as `analyseAndScan` (`NeonAdapter`) | as `analyseAndScan` |
| `analyse` | not analysed, still scanned: its classes exist for PHPStan | stays in the index: a subclass declared there is real |
| both name a file | `analyseAndScan` wins | not in the index |

Precisely: a file reached by walking a directory entry of `paths`, `scanDirectories` or the test paths is left out when
the scan excluder matches its path as PHPStan's walk spells it (the directory entry as configured, not its real path, so
an exclusion written through a symlinked directory matches). A file listed by name (a file entry of `paths`,
`scanFiles` or the test paths) stays whatever the excluder says: PHPStan registers a listed file in a single-file
source locator without consulting the excluder, so its classes exist for PHPStan. The test paths are not PHPStan's,
but the same rule holds for them: a test the user excluded from scanning is code PHPStan does not know, and its doubles
do not count.

Why it is sound, and the assumption it rests on: "no scanned subclass" stands for "no subclass" only over code that
exists. The index covers what PHPStan scans, so a subclass in a file excluded from scanning is the user's
responsibility: excluding a file from scanning states that it is not part of the code PHPStan is told about. A class
declared only in such a file is not declared in the scanned set, so it is never widened (`NOT_SCANNED`, as a vendor
class), even when PHPStan still reflects it through the autoloader.

Why the scan paths count: a `scanDirectories` entry is code that runs (a vendor-like library copied into the project),
and a subclass declared there overrides as well as one in `paths`. Why the test paths count: a test double overrides at
runtime (whether that counts is the switch). Why vendor never counts: a vendor subclass of a project class is not the
project's to answer for, and vendor receivers are never refined (`Finality` answers OPEN for a class not declared once
in the scanned set, `NOT_SCANNED`).

## Test doubles

Generated doubles, read from test code only (`TestCode::isTest()`): PHPUnit's `createMock`, `createStub`,
`createPartialMock`, `createConfiguredMock`, `createConfiguredStub`, `createMockForIntersectionOfInterfaces`,
`createStubForIntersectionOfInterfaces`, `createTestProxy`, `getMockBuilder`, `getMockForAbstractClass`,
`getMockForTrait`, `getMockClass`; Prophecy's `prophesize`; Mockery's `mock`, `spy`, `partialMock`, `instanceMock`,
`namedMock` (the second argument), the string syntax `'A[m1,m2]'`, `'A, I'` and `'overload:A'`/`'alias:A'`. The
argument is read when it is `A::class`, a string literal, `new A(...)` or an array of those; anything else makes the
double unknown.

Hand-written doubles: a subclass declared in test code. Kept apart from the production subclasses.

A counted generated double: the class is extended, every non-final method is possibly overridden, the constructor
possibly skipped (`getConstructorSkippingDoubles()`). A counted hand-written double counts precisely: the methods it
declares, whether its constructor calls the parent's. With `countTestDoubles: false`, neither kind makes its parent
extended, and an answer that relied on that says so (`FinalityAnswer::CLOSED_TESTS_UNCOUNTED`, tip "Its test doubles
are not counted.").

`orisai.trace.countTestDoubles` is `true` by default and is one switch for generated and hand-written doubles alike: a
certain finding must be provable under stated assumptions, and test code is code that runs.

- The analysis of test code always counts the doubles (the consumer file is test code): a test sees its own doubles.
- Tests outside the scanned set (outside the project's paths, the scan paths and the test paths, or excluded from scanning) are not
  seen. Their doubles do not count in either setting; a project that keeps its tests elsewhere must name them in
  `orisai.trace.testPaths`.
- An unknown double, counted, opens every class (`UNKNOWN_DOUBLES`): its class cannot be told.

## The decision (`Hierarchy\Finality`)

`ofClass($class, $consumerFile, $scope)`, `ofMethod($receiver, $method, $consumerFile, $scope)` and
`ofConstant($class, $constant, $consumerFile, $scope)` (does `static::NAME` name the class's constant) answer a
`FinalityAnswer`, in this order:
1. `final` class, enum, anonymous class, a private or `final` method, a private or `final` constant: KEYWORD (final).
2. a trait: OPEN (`NOT_A_CLASS`); never widened (below).
3. here the value dependency is recorded on `$scope`;
4. not declared exactly once, at the file PHPStan reflects, in the scanned set (vendor, two declarations): OPEN
   (`NOT_SCANNED`).
5. a counted subclass overrides the method (redeclares the constant; for a class, extends it): OPEN (`EXTENDED`).
6. test doubles counted: an unknown double OPEN (`UNKNOWN_DOUBLES`), a generated double OPEN (`DOUBLED`), else CLOSED;
   for a constant the generated doubles do not count (a generated double redeclares no constant).
7. not counted: CLOSED_TESTS_UNCOUNTED when a test subclass (overriding, redeclaring) or a double exists, else CLOSED.
8. in an `open` project the answers of 7 (and of 6's CLOSED) are OPEN (`LIBRARY`): no evidence of a subclass proves
   none in a library's users' code. The value dependency is recorded as in a closed project, so an open answer moves
   when a subclass appears.

The class-likes that are not plain classes:
- **An abstract class** is answered as any class: its code runs in its subclasses, so the question that matters is
  whether one overrides the method or redeclares the constant (`ofMethod`, `ofConstant`). An abstract method counts as
  overridden by every subclass declaring it (every concrete subclass does, itself or through a parent below the
  class). `ofClass` is EXTENDED when any subclass exists (abstract ones too: a static method called on an abstract
  subclass binds `static` to it) and CLOSED (tip "no class extends X") when none does: then no object of it exists.
- **An interface** is answered from its implementations (the classes and enums below it; a sub-interface alone
  replaces nothing): `ofClass` and `ofMethod` are EXTENDED when any exists, as an implementation may inherit the
  method from a parent outside the interface's hierarchy, which the declarations below the interface do not show;
  `ofConstant` asks the redeclarations. With none, CLOSED with the tip "Closed project: no class implements I.".
- **A trait** stays OPEN (`NOT_A_CLASS`): it is never the class of an object, PHPStan analyses its body as the body of
  each using class, and the question is asked about that class (whose subclasses the index reads, a trait's methods
  and constants included). `dependency()` answers null for it.
- **An enum** is final by the language (KEYWORD); as an implementation of an interface it counts.

`isFinal()` is true for KEYWORD, CLOSED and CLOSED_TESTS_UNCOUNTED; `isWidened()` for the last two, whose `getTip()`
("Closed project: no subclass of X overrides m()." / "Closed project: no subclass of X redeclares C." / "Closed
project: no class extends X." / "Closed project: no class implements I.", plus the uncounted sentence) a consumer appends to the certain finding it widened. Foreign traits (not declared in the scanned set) are
read through PHPStan's reflection.

## Invalidation

The index is built in the main process before analysis: `ClassHierarchyMetaExtension::getHash()` (PHPStan calls it
once, in the main process) prepares it in every project type and returns a constant, so the meta hash
never throws the result cache away.
The build is written to a snapshot the workers read, named `<pid>:<path>` (`ClassHierarchy::reference()`).
PHPStan's spawned workers find it as `orisai_trace.worker_class_hierarchy` in an ini file of a directory the main
process adds to `PHP_INI_SCAN_DIR` (`ClassHierarchy::scanDirectories()`). PHPStan keeps `PHP_INI_SCAN_DIR` out of its
container's key, so a spawned worker loads the main process's container; an environment variable would enter the key.
The setting is read only in `phpstan worker`, because every process inherits the scanned ini file from its parent.
A main process takes any other process's directory out of `PHP_INI_SCAN_DIR` before naming its own.
The directory is deleted when the main process ends, a leftover one after an hour.
A `SpawnedRunner`'s subprocesses get the snapshot as `-d orisai_trace.class_hierarchy`
([architecture.md](architecture.md#spawned-workers)); a forked worker has the build in memory.
Pinned by `WorkerSnapshotSpawnTest`.
The snapshot is named by a digest of its inputs (each scanned file's path, facts-store version and content
hash, and whether it is test code: `snapshot-<sha1>.ser`); a run whose inputs did not change opens the file instead of
reading the facts, assembling the index and writing it again (`stats()['snapshotWritten']`), and a run writing a new one deletes the other snapshots older than
`ClassHierarchy::SNAPSHOT_KEPT_SECONDS` (an hour), so a run started on the same tmpDir meanwhile still reads its own
(`ClassHierarchyTest::testARunWithTheSameInputsReusesTheSnapshot`).

The snapshot is the index, then the class-likes, each serialized on its own. A process decodes a class-like when it is
asked about: a worker reads it from the snapshot at the offset the index has, so what a worker keeps does not grow with
the project's class bodies. The main process holds the class-likes as one string, as the processes forked from it must
not share the position of an open file (`ClassHierarchy::build()`).

Cost of building it in an open project (orisai/phpstan-ext-bench, an open project, 8 processes, three runs each,
without / with the index): first runs 37.2 / 38.0 s wall (+2.1 %), 218 / 219 s user (+0.3 %); cold runs 18.6 / 18.6 s; warm
runs 2.20 / 2.25 s (+47 ms) and +38 MB peak memory (462 → 500 MB), the same a closed project already paid; measured with
the index assembled in every run. The cost is accepted: evidence counts in
every project type.

The answer is a per-class value dependency (`ClassHierarchyValueExtension`, a PHPStan 2.4 `ResultCacheValueExtension`):
`Finality` calls `$scope->trackValueDependency()` with the key `lowercase class name` (`"\0tests"` appended when the
answer counts test code), through `Support\SentText`: PHPStan sends the keys from its workers as JSON, which loses the
bytes that are not valid UTF-8, and the lost key would ask about another class. The value is a digest of what the answer reads: the subclasses with their methods, constants and traits,
the doubles when counted. A new subclass in a new file moves the digest of its
parents only; PHPStan re-analyses exactly the files that asked about them. An edit inside a method body moves nothing.
A dependent's persisted store records the same dependency with `Finality::dependency()`.

The properties the subclasses write or access are kept out of that digest, so a body edit adding a write or an access
moves nothing for the finality answers: `HierarchyAnswer::getWritesDigest()` covers them too, under the key with
`Finality::WRITES` appended (`writersOf()` and `accessorsOf()` track it, `dependency($class, $file, true)` names it).
Pinned by `ClassHierarchyTest::testThePropertiesSubclassesWriteMoveOnlyTheWritesDigest` and
`testThePropertiesSubclassesAccessMoveOnlyTheWritesDigest`.

A config change moving a file in or out of the scanned set (`excludePaths`, `paths`, `scanDirectories`, the test
paths) cannot serve a stale membership. PHPStan's result cache meta holds the project config (`excludePaths` is not
among its `parametersNotInvalidatingCache`), so a change written there re-analyses everything. Independently of that,
membership is no cached fact of the index: each run lists the set again from the current configuration,
`HierarchyFactsStore` keys only a file's own facts (by path and content hash), and the snapshot is the build of the
running main process (named by its pid). The digest of each parent moves as for a new or removed file, so a change the
meta does not see (test paths read from composer's `autoload-dev`) still re-analyses the files that asked
(`ClassHierarchyTest::testAnExclusionChangeMovesTheDigestWithoutTokenising`, a warm build tokenising 0).

Cold cost: `Hierarchy\ScannedFacts` tokenises each scanned file its store lacks once, for the hierarchy facts and the
token facts (`Support\TokenFactsStore`) together, in forked workers (`ScannedFactsTest`). A `ForkedRunner` given the
hierarchy builds it before it forks, so no worker builds it again; the runner of `ScannedFacts` has none, as the
hierarchy waits for it.

Warm cost: the scanned directories are listed and the scanned files hashed (by content, `Support\FileHashes`); no file
is tokenised. `HierarchyFactsStore` keeps the facts of every file under its content hash in one file in
`%tmpDir%/orisai-trace/hierarchy/`, read only when the inputs changed. Both stores are read again and written under a
lock (`StoreDirectory::change()`), so a process keeps what another one wrote since it read them. Counted by `ClassHierarchy::stats()`, never timed:

| Corpus | Files | Directories | Tokenised cold | Tokenised warm |
|---|---|---|---|---|
| `ClassHierarchyTest` fixture | 17 | 2 | 17 | 0 |
| orisai/phpstan-ext-bench (app, scripts, lib; php and latte) | 3666 | 153 | 3666 | 0 |

Pinned: `ClassHierarchyTest` (a new file moves the digest and its removal moves it back, a body edit keeps it, a mock
moves it only when tests count, a warm build tokenises 0, each `excludePaths` form), `ScanExclusionWiringTest` and
`LegacyScanExclusionWiringTest` (the container's `excludePaths`, structured and flat, reach the scanned set), phpstan-nette's `ClosedProjectInvalidationTest` (forked and
spawned workers: a subclass added in a new file re-analyses the control and the new file and turns the certain finding
possible, removing it turns it back, an unrelated edit re-analyses that file alone; warm runs tokenise 0).

## Traps and how each is handled

| Trap | Handling |
|---|---|
| `class_alias()` with literals | the alias names the original class: a class extending the alias joins the original's subclasses; `canonicalName()` resolves it, `aliasDependency()` is what the resolution rests on |
| a declaration under `if (false)` / `if (0)`, or after a top-level `return`/`exit` | not read |
| `class_alias()` otherwise | not read |
| `eval` | not read |
| anonymous class | a subclass without a name; it overrides like any other |
| abstract classes, interfaces | answered from their subclasses / implementations |
| traits | never widened (`NOT_A_CLASS`): asked through the using class |
| enums | final by the language |
| a class declared more than once (two files, or `if`/`else` in one) | `NOT_SCANNED`: not declared once |
| a conditional subclass | counts: it may exist |
| a trait the index does not know | the class using it may override any method |
| `__call()` | not consulted: a call PHPStan resolves to a declared method is that method |
| vendor subclass | not scanned; a vendor class is never widened |

## The consumers

- The core: `ScopeFeed::boundByCall()` binds a method's listed side effects to the declared method when no scanned
  subclass overrides it (reason `sideEffectsClosedProject`), and reads `new static` / `static::m()` as the lexical class
  under the same answer. Its measured effect: [semantics-measurements.md](semantics-measurements.md#listed-side-effects).
- The core's `ScopeFeed::boundByCall()` stays keyword-only in an open project (`closedFinal()` asks
  `isClosedProject()`): binding a listed side effect needs the absence of an override proven.
- The core's composer, when handed a `Finality` (`Composer::followImplementations()`): in a closed project a call of an
  abstract method runs the join of the implementations `hierarchyOf()` lists (`getConcreteSubclasses()`), its value
  dependency handed by `Composer::getValueDependencies()`
  ([semantics.md](semantics.md#abstract-methods-join-their-implementations)).
- phpstan-nette: `AttachmentTraceHooks::mayOverride()` (the attachment trace of the component rules); its other
  optimistic sites are listed in its `docs/internals/closed-project-combinations.md`; the factory join of its traces
  reads `HierarchyAnswer::getConcreteSubclasses()` in both project types.
