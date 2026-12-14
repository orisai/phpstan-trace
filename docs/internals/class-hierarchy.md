Maintainer documentation; the user-facing guide is ../../README.md.

# The class hierarchy of the scanned code

Built 2026-12-06 (branch `wip/class-hierarchy`); the source the study's "Overridable methods in a `closed` project"
([general-semantics.md](general-semantics.md#phpstans-listed-side-effects-as-call-defaults-2026-12-04)) found missing.
The owner's rulings it implements: the index is the core's; in a `closed` project "no scanned subclass of X (overriding
m)" is equivalent to `final`; the optimistic sites of the dependents become conservative for open projects and for
extended classes; test doubles count by default, one switch `countTestDoubles` for generated and hand-written doubles
(owner, 2026-12-06: "Agreed" to the recommendation of phpstan-nette's `docs/internals/closed-project-combinations.md`,
which measured the four combinations); a file listed by name stays in the index even when excluded (owner, 2026-12-06:
"Keep it", [below](#excludepaths)).

Since 2026-12-08 the index is built in every project type (owner: "Build the index in every project type, so
evidence found in the project always counts, and only the absence of evidence differs."; phpstan-nette's
design-rulings.md "Evidence of a subclass counts in every project type"): an answer resting on evidence (a scanned
subclass, a counted double) is the same in an open project as in a closed one; where a closed project answers `final`
from the absence of evidence (CLOSED, CLOSED_TESTS_UNCOUNTED), an open one answers OPEN (`LIBRARY`), read as written by
the dependents. `Finality::isClosedProject()` tells the dependents which reading applies.

## What it holds

Per class-like (`Hierarchy\DeclarationScanner`, a token scan, no parser): the kind (class, interface, trait, enum), the
name (null for an anonymous class), the parent, the interfaces (or the parents of an interface), the used traits, the
declared methods (name, visibility, `final`, `abstract`, `static`; a trait method aliased by `as` counts under its new
name), the declared constants (name, visibility, `final`; since 2026-12-07), the properties its body may write (since
2026-12-07, below), `final`, `abstract`, whether the declaration is conditional (inside a function, an `if` or any other block but a
namespace), its line, and for a class with a constructor whether it calls `parent::__construct()`.

Per file besides: the literal `class_alias('A', 'B')` / `class_alias(A::class, B::class)` pairs and the test doubles
(below). An `eval` and a `class_alias()` with an argument it cannot read are not read
([below](#what-the-index-does-not-read-2026-12-11)).

`Hierarchy\ClassHierarchy` joins the files: for a class, its production subclasses and its test-declared subclasses,
direct and transitive (through aliases, anonymous classes included), the generated doubles of it or of a subclass, the
unknown doubles. `Hierarchy\HierarchyAnswer` answers "is X extended", "the subclasses of X", "does a subclass override
m" (`getOverriders(m)`: the subclasses declaring m, or using a trait the index does not know), "does a subclass
redeclare constant c" (`getRedeclarers(c)`, the same with constants, a trait's constants included), "is X declared
once".

### What the dependents read (2026-12-07)

`Finality::hierarchyOf($class, $consumerFile, $scope)` hands a dependent the `HierarchyAnswer` of a class in either
project type (null for a final class, an enum, a trait, a class not declared once in the scanned set), its dependency
tracked on the scope:
- **the subclasses with their files**: `getSubclasses()` (counted ones), `getConcreteSubclasses()` (no abstract class,
  interface or trait: those of which an object exists, anonymous classes and enums included); each entry's `file`,
  `line`, `kind`, `abstract`, `parent`;
- **what each declares**: an entry's `methods` (lowercase name => name, visibility, `final`, `abstract`, `static`) and
  `constants` (name => visibility, `final`), its known traits' included, `foreignTraits` the unknown ones (which may
  declare anything); `getDeclaration()` is the class's own entry;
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
- **property accesses** (2026-12-11): `Finality::accessorsOf($class, $property, $consumerFile, $scope)`
  (`HierarchyAnswer::getAccessors()`): the counted subclasses whose body accesses the property at all, read or
  written: every `->p`, `?->p` or `::$p` that is no method call (`->p(`), a write included. A subclass may change what
  a property holds without writing it (`$this->form->addText('x')` reads `form`). `*` (a dynamic name) and a trait the
  index does not know count for every property, as for the writes; a generated double has no code of the project and
  accesses nothing. Tracked under the writes key (`dependency($class, $file, true)`), so a body edit adding an access
  moves only that digest. The facts store format is 6.

### What the index does not read (2026-12-11)

The owner's ruling: "I'd just ignore eval because it is almost never used and frowned upon and I doubt it would be used
for components. Unreadable class_alias can be ignored as well." An `eval` and a `class_alias()` with an argument the
scan cannot read (not a string literal or `X::class`, or naming more than one class) are skipped by
`DeclarationScanner`, in every project type: a class declared through either is not in the index, as one in an
excluded file is not, and every class keeps its answer. Until then either made the index incomplete for every class
(`Finality` answered OPEN, `INCOMPLETE`; `hierarchyOf()` null), so one `eval` anywhere in the scanned code, a test's
included, turned every closed project's widening off. A readable `class_alias('A', 'B')` keeps doing what it did: `B`
names `A`, so a class extending `B` is a subclass of `A` (and of `B`), the answers about either name are the same.

Nothing makes the index incomplete for every class any more (`HierarchyAnswer::isComplete()` and the reason
`INCOMPLETE` are gone; the facts store format was 4, 5 since the next section). What is still not known, per class, and answered as before:
- a class not declared exactly once, at the file PHPStan reflects, in the scanned set (vendor, two declarations, a
  class only an `eval` or an excluded file declares): OPEN (`NOT_SCANNED`), `hierarchyOf()` null;
- a trait the index does not know, used by a subclass: the subclass may declare any method or constant and write any
  property (`foreignTraits`);
- a test double of a class the scan cannot read, when doubles count: every class OPEN (`UNKNOWN_DOUBLES`);
- code outside the scanned set (vendor, an excluded file, tests outside the test paths): not seen, the user's to answer
  for ([below](#excludepaths)).

### Declarations that never run, and aliases (2026-12-11)

The pattern of nette's compatibility files (and of any library renaming a class):

```php
class_alias(NewName::class, OldName::class);
if (false) {
	/** @deprecated use NewName */
	class OldName extends NewName {}
}
```

At runtime `OldName` is `NewName`; the declaration never runs, it only tells IDEs and PHPStan the old name. The owner
(2026-12-11): "the if(false) with class alias and dead class definition. phpstan races in that case but for our
analysis it might create a lot of random positive reports so we might need our own wrapper for that. Nette packages
use it." and "Technically alias is not extends and it might lead to different results but if it is the only option,
then ok."

Until then the index read the dead declaration as a subclass: `NewName` was extended (EXTENDED for the class; a body
declaring a method made it an overrider, a constant a redeclarer), so a closed project never read `NewName` as final;
`OldName`, resolved through the alias, answered `NewName`'s subclasses, the dead one among them, and where PHPStan
reflected the dead declaration from another file than `NewName`'s, `OldName` was `NOT_SCANNED`. In the same file or
not, alias before or after the declaration, `if (false)`, `if (0)` or after `return`, the answers were the same.

Now:
- **Code that cannot run is not read** (`DeclarationScanner`): the block of `if (false)` / `if (0)` (`FALSE`, `\false`;
  the brace form, not `if (false):`; an `elseif`/`else` of it is read), and everything after a `return`, `exit` or
  `die` that starts a statement at the top level of the file (of a namespace block too: it ends the file). Nothing in
  it counts: no class, alias or double. A conditional `exit` (`$ok or exit;`, `if ($x) return;`) is not such a stop.
- **A dead declaration without an alias is no class** (the coordinator's recommendation): it never exists at runtime;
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
- **The resolution is a dependency of its own** (2026-12-11, later): a dependent keying its own answers by the
  resolved name (phpstan-nette's class-keyed lookups) reads the alias table, not a class's hierarchy, so
  `Finality::canonicalName($name, $scope)` and `canonicalClass($class, $scope)` track the key `lowercase name` +
  `Finality::ALIASES` on the scope, and `Finality::aliasDependency($name)` names it for a store without one. Its value
  (`ClassHierarchy::aliasDigest()`) is the chain of names the asked one resolves through, as spelled, and the aliases
  of the original it ends at: it moves when an alias for or of the name appears or goes, in any scanned file, and
  nowhere else (a dead declaration's body, an unrelated alias, a subclass). Pinned:
  `ClassHierarchyTest::testTheAliasDigestMovesWhenAnAliasForOrOfTheNameAppearsOrGoes`; phpstan-nette's
  `AliasResolutionInvalidationTest`.

The facts store format was 5 (6 since the properties a body accesses, below). Pinned: `DeclarationScannerTest::testCodeThatCannotRunIsNotRead`,
`testABracedNamespaceEndsAtItsTopLevelExit`, `ClassHierarchyTest::testADeclarationThatNeverRunsBesideAnAliasIsTheOriginal`
(alias and dead declaration in the original's file and in another), `testADeclarationThatNeverRunsIsNoClass`,
`FinalityTest` (`Renamed` / `RenamedOld`).

## The scanned set (`Hierarchy\ScannedFiles`)

The union of PHPStan's `paths`, `scanFiles`, `scanDirectories` and the test paths of `Support\TestCode`
(`orisai.trace.testPaths`, or composer's `autoload-dev`), minus what PHPStan does not scan (owner's ruling 2026-12-06:
"phpstan completely ignores excluded paths, we should do so too"), with these exceptions:
- never vendor: a directory holding `composer/installed.php` or `composer/installed.json` is skipped with everything
  below it, and a listed file below such a directory is skipped;
- never PHPStan's `tmpDir`;
- a symlinked directory is not followed (a loop would never end; the target is scanned when it is listed itself);
- files of a directory count by PHPStan's `fileExtensions`; a listed file counts whatever its extension.

### `excludePaths`

The exclusion is PHPStan's own predicate: the service `fileExcluderScan` (`FileExcluderFactory::createScanFileExcluder()`,
the matcher PHPStan's directory scan of `paths` and `scanDirectories` applies through `fileFinderScan`). Neither the
service nor `FileExcluder::isExcludedFromAnalysing()` is `@api`; the one call is in `ScannedFiles::walk()`, listed in
[phpstan-2.4.md](phpstan-2.4.md#phpstan-trace). phpstan-nette already takes `fileExcluderAnalyse` and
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
possibly skipped (recorded, no consumer reads it yet). A counted hand-written double counts precisely: the methods it
declares, whether its constructor calls the parent's. With `countTestDoubles: false`, neither kind makes its parent
extended, and an answer that relied on that says so (`FinalityAnswer::CLOSED_TESTS_UNCOUNTED`, tip "Its test doubles
are not counted.").

Settled:
- The analysis of test code always counts the doubles (the consumer file is test code): a test sees its own doubles.
- Tests outside the scanned set (outside `paths`, the scan paths and the test paths, or excluded from scanning) are not
  seen. Their doubles do not
  count in either setting; a project that keeps its tests elsewhere must name them in `orisai.trace.testPaths`.
- An unknown double, counted, opens every class (`UNKNOWN_DOUBLES`): its class cannot be told.

## The decision (`Hierarchy\Finality`)

`ofClass($class, $consumerFile, $scope)`, `ofMethod($receiver, $method, $consumerFile, $scope)` and
`ofConstant($class, $constant, $consumerFile, $scope)` (does `static::NAME` name the class's constant) answer a
`FinalityAnswer`, in this order:
1. `final` class, enum, anonymous class, a private or `final` method, a private or `final` constant: KEYWORD (final).
2. (removed 2026-12-08: an `open` project answered OPEN (`LIBRARY`) here, before reading the index.)
3. a trait: OPEN (`NOT_A_CLASS`); never widened (below).
4. here the value dependency is recorded on `$scope`;
5. not declared exactly once, at the file PHPStan reflects, in the scanned set (vendor, two declarations): OPEN
   (`NOT_SCANNED`).
6. (removed 2026-12-11: an index made incomplete by an `eval` or an unreadable `class_alias()` answered OPEN
   (`INCOMPLETE`) for every class; [above](#what-the-index-does-not-read-2026-12-11).)
7. a counted subclass overrides the method (redeclares the constant; for a class, extends it): OPEN (`EXTENDED`).
8. test doubles counted: an unknown double OPEN (`UNKNOWN_DOUBLES`), a generated double OPEN (`DOUBLED`), else CLOSED;
   for a constant the generated doubles do not count (a generated double redeclares no constant).
9. not counted: CLOSED_TESTS_UNCOUNTED when a test subclass (overriding, redeclaring) or a double exists, else CLOSED.
10. in an `open` project the answers of 9 (and of 8's CLOSED) are OPEN (`LIBRARY`): no evidence of a subclass proves
    none in a library's users' code. The value dependency is recorded as in a closed project, so an open answer moves
    when a subclass appears.

The class-likes that are not plain classes (decided 2026-12-07; until then all three answered `NOT_A_CLASS` without
reading the index, which read an abstract class's helpers as written in a closed project too):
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
once in the coordinator) prepares it in every project type (since 2026-12-08) and returns a constant, so the meta hash
never throws the result cache away. The build is written to a snapshot the workers read, named `<pid>:<path>`
(`ClassHierarchy::reference()`). PHPStan's spawned workers find it as the setting
`orisai_trace.worker_class_hierarchy` of an ini file `orisai-trace-ini-<pid>/orisai-trace.ini` in the snapshot
directory, which the main process adds to `PHP_INI_SCAN_DIR` (`ClassHierarchy::scanDirectories()`: an unset variable
keeps PHP's compiled-in directory as a blank entry, an empty one stays empty besides it, the directory of another
process's snapshot is taken out). PHPStan leaves `PHP_INI_SCAN_DIR` out of the key of its container, so a spawned
worker loads the main process's container: before 2026-12-14 the snapshot was named in an environment variable
holding the main process's pid, which PHPStan folds into the key, and every run's workers compiled a container of
their own. The setting is read only in a worker (`phpstan worker`): any process inherits the scanned ini file from
whatever started it, a main process too, which builds its own hierarchy and names its own snapshot in place of the
inherited one (`prepare()` takes any other out of `PHP_INI_SCAN_DIR` first, also where it names none); a worker's main
process is the one that named it. The directory goes when the main process ends, one left by a process that did not
end cleanly when it is an hour old. A `SpawnedRunner`'s subprocesses get the snapshot as the setting
`-d orisai_trace.class_hierarchy` ([architecture.md](architecture.md#spawned-workers)); a forked worker has the build
in memory. So no worker rebuilds (`WorkerSnapshotSpawnTest`: forked and spawned workers, an inherited ini file naming
a stale snapshot, the second of two runs compiling no container). The snapshot is named by a digest of its inputs (each scanned file's path, facts-store version and content
hash, and whether it is test code: `snapshot-<sha1>.ser`); a run whose inputs did not change keeps the file instead of
writing it again (`stats()['snapshotWritten']`), and a run writing a new one deletes the other snapshots older than an
hour (`ClassHierarchyTest::testARunWithTheSameInputsReusesTheSnapshot`).

Cost of building it in an open project (2026-12-08, phpstan-nette-benchmark, an open project, 8 processes, three runs
each, before / after): first runs 37.2 / 38.0 s wall (+2.1 %), 218 / 219 s user (+0.3 %); cold runs 18.6 / 18.6 s; warm
runs 2.20 / 2.25 s (+47 ms) and +38 MB peak memory (462 → 500 MB), the same a closed project already paid. The warm
47 ms: listing the directories ~9 ms, hashing and reading the facts plus assembling the index ~20 ms, writing the
snapshot (5.7 MB) ~12 ms; the last is now skipped when the inputs did not change, the remaining ~30 ms are in
[follow-ups.md](follow-ups.md).

The answer is a per-class value dependency (`ClassHierarchyValueExtension`, a PHPStan 2.4 `ResultCacheValueExtension`):
`Finality` calls `$scope->trackValueDependency()` with the key `lowercase class name` (`"\0tests"` appended when the
answer counts test code). The value is a digest of what the answer reads: the subclasses with their methods, constants and traits,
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

Warm cost: the scanned directories are listed and the scanned files hashed (by content, `Support\FileHashes`); no file
is tokenised. `HierarchyFactsStore` caches each file's facts under its content hash in
`%tmpDir%/orisai-trace/hierarchy/`. Counted by `ClassHierarchy::stats()`, never timed:

| Corpus | Files | Directories | Tokenised cold | Tokenised warm |
|---|---|---|---|---|
| `ClassHierarchyTest` fixture | 17 | 2 | 17 | 0 |
| phpstan-nette-benchmark (app, scripts, lib; php and latte) | 3666 | 153 | 3666 | 0 |

Pinned: `ClassHierarchyTest` (a new file moves the digest and its removal moves it back, a body edit keeps it, a mock
moves it only when tests count, a warm build tokenises 0, each `excludePaths` form), `ScanExclusionWiringTest` and
`LegacyScanExclusionWiringTest` (the container's `excludePaths`, structured and flat, reach the scanned set), phpstan-nette's `ClosedProjectInvalidationTest` (forked and
spawned workers: a subclass added in a new file re-analyses the control and the new file and turns the certain finding
possible, removing it turns it back, an unrelated edit re-analyses that file alone; warm runs tokenise 0).

## Traps and how each is handled

| Trap | Handling |
|---|---|
| `class_alias()` with literals | the alias names the original class: a class extending the alias joins the original's subclasses; `canonicalName()` resolves it, `aliasDependency()` is what the resolution rests on |
| a declaration under `if (false)` / `if (0)`, or after a top-level `return`/`exit` | not read (2026-12-11) |
| `class_alias()` otherwise | not read (2026-12-11) |
| `eval` | not read (2026-12-11) |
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
  under the same answer. Differential: [side-effects-differential.md](side-effects-differential.md#closed-project-2026-12-06).
- The core's `ScopeFeed::boundByCall()` stays keyword-only in an open project (`closedFinal()` asks
  `isClosedProject()`): binding a listed side effect needs the absence of an override proven.
- The core's composer, when handed a `Finality` (`Composer::followImplementations()`): in a closed project a call of an
  abstract method runs the join of the implementations `hierarchyOf()` lists (`getConcreteSubclasses()`), its value
  dependency handed by `Composer::getValueDependencies()`
  ([general-semantics.md](general-semantics.md#an-abstract-method-joins-its-implementations-2026-12-12)).
- phpstan-nette: `AttachmentTraceHooks::mayOverride()` (the attachment trace of the component rules); its other
  optimistic sites are listed in its `docs/internals/closed-project-combinations.md`; the factory join of its traces
  reads `HierarchyAnswer::getConcreteSubclasses()` in both project types.
