Maintainer documentation; the user-facing guide is ../../README.md.

# Object identity

`spl_object_id()` is used about 270 times across the core and its dependents: to remember a fact about a node, a
context or a value object without a lookup by content. This guide says when that is safe, how to write it, how to test
it, and how the convention test keeps it so; the tables below classify every call of the core.

## Why an id is not a name

An object's id is its slot in PHP's object store. When the object is freed, the slot is free, and the next object
created takes it — the most recently freed slot first:

```php
$a = new stdClass();
$id = spl_object_id($a);
unset($a);
$b = new stdClass();
spl_object_id($b) === $id; // true
```

So a map keyed by the id of an object that is gone answers for whichever object takes the id next. Nothing fails: the
answer is simply another object's — rare, dependent on the order of allocations, and wrong.

The worked example (`MethodSummariesIdentityTest`), a `MethodSummaries::of()` keeping no holder:

```php
return $this->summaries[spl_object_id($node)] ??= SummaryBuilder::build($node);
```

A consumer hands it a short-lived node (a construction script made for one trace); after the trace the node is freed,
a node created later — another body — takes its id, and `of()` gives it the script's summary. Which body is hit, and
whether any is, depends on what the process allocated in between.

`spl_object_hash()` is no way out: it is derived from the same slot, so it is reused exactly the same way (checked on
PHP 7.4.33 and 8.4.27: freeing an object and creating another gives the new one both the old id and the old hash). It
is the same identity as a 32-character string — a larger key and more memory — so the code uses one form only,
`spl_object_id()`.

## The rule

An object's id is used only within one process run and only while the object is provably alive: something holds it
for as long as an entry keyed by its id can be read, or the entry checks it is still the same object. Every use is one
of these:

- **a** — the entry keeps the object (strongly, or a `WeakReference`) and compares it with `===` on read, or keeps a
  digest of everything the answer depends on and compares that;
- **b** — the map's owner holds the objects for the map's lifetime and releases both together;
- **c** — the map lives within a call that holds the objects, or is looked up only by objects alive when every entry
  was made (an id of a dead object can only be taken by an object created after it).

Forbidden:

- **d** — an id of an object nobody holds, kept beyond the call (a memo outliving its objects);
- **e** — an id leaving the process or the run: anything persisted (a result cache, a stored answer), a cache key or a
  salt, a message, the output or its order (sorting or numbering by id makes two runs differ).

## The allowed patterns

**The entry keeps the object and checks it** (a) — safe whatever the map's lifetime; the map keeps the objects alive
while it lives:

```php
$id = spl_object_id($node);
$known = $this->answers[$id] ?? null;
if ($known !== null && $known[0] === $node) {
	return $known[1];
}

$answer = $this->compute($node);
$this->answers[$id] = [$node, $answer];

return $answer;
```

**The owner holds the objects for the map's lifetime** (b) — the map and the holder are emptied together:

```php
public function of(Node $node): Summary
{
	$id = spl_object_id($node);
	$this->summarised[$id] = $node;

	return $this->summaries[$id] ??= Summary::build($node);
}

public function release(): void
{
	$this->summaries = [];
	$this->summarised = [];
}
```

The holder may be another structure that provably outlives the map: the syntax tree whose attribute the map is
(`VariableEffects` keys the nodes of its own body), a memo of the same owner (`Composer::$synthesized`).

**A map local to a call** (c) — dedup or membership within one call, while the objects are in hand:

```php
$seen = [];
foreach ($effects as $effect) {
	$seen[spl_object_id($effect->getVariable())] = $effect->getVariable();
}
```

Iterate it in insertion order, never sorted by its keys.

**A weak reference** (a) — for a map that lives longer than the objects should (the process), where holding them
would keep released syntax trees in memory:

```php
$known = $this->entries[$key] ?? null;
if ($known !== null && $known[0]->get() === $body) {
	return $known[1];
}

$this->entries[$key] = [WeakReference::create($body), $answer];
```

A stale entry stays until its key is written again; that costs its slot, never a wrong answer.

**A `WeakMap`** — keys by the object itself and drops the entry with it; native on PHP 8, on PHP 7.4 only through a
polyfill (`benmorel/weakmap-polyfill`). Not used by these packages: see [WeakMap](#weakmap).

```php
$this->answers ??= new WeakMap();
return $this->answers[$node] ??= $this->compute($node);
```

## WeakMap

Whether a `WeakMap` (or its PHP 7 polyfill, which `orisai/object-mapper` uses) fits the maps of the core and its
dependents.

**How the polyfill works.** On PHP 7 it declares a global `WeakMap` class (on PHP 8 the file declares nothing and the
native class is used): two arrays keyed by `spl_object_id()`, a `WeakReference` per key and the value, every
`offset*()` checking the reference (a dead one is dropped on access) and sweeping all entries every 100 accesses or
every tenth of the map's size, plus a sweep after each GC run.

**Cost per access** (2 000 000 reads over 1 000 live objects, best of 3, CPU time, load below 4; the bare loop
subtracted):

| | PHP 7.4.33 | PHP 8.4.27 |
|---|---|---|
| `$map[spl_object_id($o)]` (b, c) | 12 ns | 13 ns |
| entry `[$o, $value]`, `===` (a) | 45 ns | 48 ns |
| entry `[WeakReference, $value]`, `->get() ===` (a) | 56 ns | 56 ns |
| `$weakMap[$o] ?? null` | 887 ns (polyfill) | 11 ns (native) |

On PHP 7.4 the polyfill is about 70 times an int-keyed array: `??` is `offsetExists()` and `offsetGet()`, two method
calls with the housekeeping counter each. The core's hot maps (the facts of a body, the composer's memos) are hit
millions of times a run; the polyfill there would cost seconds on PHP 7.4.

**Values referencing their key leak with the polyfill.** A map of a body to its summary keeps the summary, which keeps
the body: the polyfill holds the value strongly, so the key never dies and the entry is never dropped (checked: on
7.4.33 the key stays alive after `gc_collect_cycles()`; on 8.4.27 the native map frees it). That is the shape of
`MethodSummaries`, the one large process-long map.

**In PHPStan's process.** PHPStan's phar prefixes its own vendor, so it does not ship a `WeakMap` class; the polyfill
would come from the analysed project's vendor (one copy, through Composer) and only on PHP 7. Another extension bundling
its own unscoped copy would make the first loaded win — the same API, so no break, but nothing guarantees which.
On PHP 8 the dependency is dead weight.

**Per lifetime class.**

- Within a call, a trace, a body's facts (b, c): int-keyed arrays. The holder is there anyway, a `WeakMap` frees
  nothing earlier, and on PHP 7.4 it costs 70 times as much.
- Process-long, keyed by nodes the map itself must keep (`MethodSummaries`: a summary is reused because the node
  stays): holding (b). A `WeakMap` would drop the summaries of every vendor body only the summaries hold, and on PHP 7.4
  it leaks them anyway.
- Process-long, keyed by nodes others hold (`LivingTrees::$owners`, `DeclarationMemo`, nette's
  `AssignedValueTyper`): a `WeakReference` with `===` (a). A `WeakMap` would also drop the dead entries' slots, but
  these maps are small, a stale slot is overwritten by its key's next write, and `AssignedValueTyper`'s are released
  with the summaries; not worth a dependency for three packages.

The choice rests on PHP 7.4 support: on PHP 8 alone the native `WeakMap` is the right tool for the process-long maps
keyed by nodes others hold, at the cost of an int-keyed array.

## Testing it

A fix comes with a deterministic test (`MethodSummariesIdentityTest`, `ComposerIdentityTest`,
`DeclaredClassesIdentityTest`): free the object, create probes until one takes its id or every freed id is taken again
(`Tests\…\FreedIds::takenBy()`, a run of 1000 new ids), then assert either that no probe takes the id (the object is
held: patterns a, b) or that the probe taking it gets its own answer (a weak reference). Counts, never time. Make the
probes' closure and their shared sub-nodes before freeing the object — the most recently freed slot is taken first, by
whatever is created next — and confirm the test fails without the fix.

## The convention test

`Unit\Architecture\ObjectIdentityTest` (one in each package) lists every `spl_object_id()` call of `src/` by file and
method with its class, one letter per call in order (`'runTarget' => 'bbbb'`), and fails on a call not listed, a call
listed and gone, a class other than a, b or c, and any `spl_object_hash()` call. Adding a call: decide its class with
the holder or the check that makes it so, add the row to the package's table here (or in the dependent's
`docs/internals/object-identity.md`), and add the letter to the test. A d or e has no letter: it is fixed instead.

The dependents keep their own tables: orisai/phpstan-nette and orisai/phpstan-spaghetti
`docs/internals/object-identity.md`.

## Lifetimes and holders

- **The syntax tree of a body**: the facts of a body (`VariableEffects`, its `ControlFlow`, `ScopeFacts`, `Structure`,
  `ObjectFacts`) are an attribute of the body's node and keep the node, so they are freed with the tree; their maps are
  keyed by nodes of that tree (its statements, expressions, parameters, the `Doc` comments of its attributes), which
  the tree holds. `VariableEffectsBuilder` walks only that tree; the arguments it makes for `call_user_func_array()` are
  never keyed.
- **A trace**: a `Composer` (with `CallableComposition`), its `Frame`s, `PathState`s and a `TraceRecording` live for one
  trace. The nodes they key are the nodes of the bodies the trace reads, held by `MethodSummaries` (`$parsed`,
  `$summarised`, and every summary's program; nothing releases the summaries during a trace), the calls the composer
  makes itself, held by its own memos (`$synthesized`, `$storeSites`, `$hookCalls`, `$magicAccesses`, `$callbacks`),
  and the nodes it makes for the driver's calls (`invokeWith()`, `invoke()`, `fireEvent()`), held by `$driven`.
- **The process**: `MethodSummaries` (until `release()`, which drops `$summaries`, `$summarised` and `$collected`
  together), `SharedRichParser`, and the `DeclarationMemo` a consumer keeps for its traces.

## The calls

| File::method | Keyed | Map | Lifetime | Class, holder |
|---|---|---|---|---|
| `Summary/MethodSummaries::of` | body node | `$summaries` | process, until `release()` | b: `$summarised` |
| `Summary/MethodSummaries::collected` | body node | `$collected` | process, until `release()` | b: `$summarised` (`of()` first) |
| `Parse/LivingTrees::add` | first statement of a file | `$owners` | process | a: `WeakReference`, `===` |
| `Dispatch/DeclaredClasses::remembered` | expression | `DeclarationMemo::$entries` | process (the consumer's memo) | a: with the body as `WeakReference`, `===` |
| `Compose/Frame::declarationKey` | frame's body | `DeclarationMemo::$entries`, `DeclaredClasses::$assigned` | process (the consumer's memo), the hooks' (a trace) | a: `WeakReference` or the entry's body, `===` |
| `Compose/CallableComposition::isAssignedOnce` | frame's body | `$assignedOnce` | trace | a: entry keeps the body |
| `Compose/CallableComposition::capturesByValue` | body | `$capturedByValue` | trace | b: summaries |
| `Compose/CallableComposition::createdBefore` | assignment | `$createdBefore` | trace | b: summaries |
| `Compose/CallableComposition::createdInArguments` | call | `$createdByCall` | trace | b: summaries / composer memos |
| `Compose/CallableComposition::iteratedAs` ×2 | call site, synthesized call | `$iterated` | trace | b: summaries / `$synthesized` |
| `Compose/CallableComposition::releasedHanded` | handed expression | local name `"\0released:<id>"` | trace | b: summaries |
| `Compose/CallableComposition::resultOf` | call site | local name `"\0callee:<id>"` | trace | b: summaries / composer memos |
| `Compose/CallableComposition::runClosure` | closure | frame key `closure:<id>` | trace | b: `$callables` and summaries |
| `Compose/CallableComposition::runTarget` ×4 | call site, handed arguments | `$synthesized` key, local name, `$iterated` | trace | b: the site by summaries / composer memos, the arguments by the entry's call |
| `Compose/CallableComposition::storedCallables` | statement | `$storeSites` key | trace | b: summaries |
| `Compose/Composer::appendedHandlers` ×3 | handler expression, event call | local `$ownNodes`, local name set and cleared | one call | c |
| `Compose/Composer::callSite`, `deferred`, `calledBack` | call | `$iterated`, `$callbackCalls` | trace | b: summaries / composer memos / `$driven` |
| `Compose/Composer::environment` | function-likes around a callable | `$environments` key | trace | b: the entry's `FrameWrites::$around` |
| `Compose/Composer::escapingArguments` | argument value | local `$calledBack` | one call | c: looked up by the call's arguments, alive throughout |
| `Compose/Composer::handedToModel` ×4 | call, callback receiver, made call | `$callbacks` key, `$callbackCalls`, local `$calledBack` | trace / one call | b, b, b: `$callbacks`; c |
| `Compose/Composer::implemented`, `joinedAll` | call | `$joinedCalls` key | trace | b: summaries / composer memos / `$driven` |
| `Compose/Composer::includeReach` | statement | `$includeReaches` | trace | b: summaries (a summary's program) |
| `Compose/Composer::invokeClosure` | closure from the driver | frame key `closure:<id>` | trace | b: `MethodSummaries::$summarised` (`of()` before the body runs) |
| `Compose/Composer::magicAccess` ×2, `propertyAccess` | property fetch | `$magicAccesses`, `$hookCalls` | trace | b: summaries |
| `Compose/Composer::neverReturns` | call | `$neverReturning` key | trace | b: summaries / composer memos |
| `Compose/Frame::__construct` | the call entering the frame | `callSite`, hence `activation()` | trace | b: summaries / composer memos / `$driven` |
| `Compose/FrameWrites::solve`, `taken` | variable effect | `$assigned` | the object | b: `$writes` |
| `Compose/ValueId::result` | call | local name `"\0call:<id>"` | trace | b: as `Frame` |
| `Compose/AssumedOutcomes::split` | `PathState` | local `$distinct` | one call | c: dedup, first occurrence kept (order not by id) |
| `Debug/TraceRecording::*` ×14 | call | `$resolutions`, `$refusals`, `$targetMethods`, `$ownTargets`, `$entered` | trace (a dump) | b: as `Frame` |
| `Debug/TraceDump::render`, `losses` | call | local `$explained` | one call | c: the recording holds the calls |
| `Facts/Assumptions::with`, `withCall`, `withCallEffects`, `callEffectAt`, `tierAt` | operation, call | `$operations`, `$calls` | the value | a |
| `Facts/ControlFlow::knows`, `before`, `after` | node of the body | `$entries`, `$exits` | body | b: the body (`$node`) |
| `Facts/ControlFlow::in` | assumptions | `$reaching` key | body | b: `$assumed` (always passed through `assumed()`, dropped only with `$reaching`) |
| `Facts/ControlFlow::assumed`, `in` (what stays in `$assumed`), `operationPositions` ×2, `indexOf` ×2 | assumptions, operation, effect | `$assumed`, `$operationIndexes`, `$indexes` | body | a |
| `Facts/ObjectFlow::*` ×10 (`discard` a) | node of the body | build state, `$calls`, `$sites`, `$events`, `$discarded` | one build | b: the body (`$facts`); `discard` a |
| `Facts/ScopeFacts::*` ×16 | node of the body, assumptions | `$calls`, `$conditions`, `$loops`, `$clones`, `$writeBacks`, `$callsByNode`, `$argumentsByValue`, `$flows`, `$objects` | body | a (`objects()`, `flow()` by the digests of the feeds and the assumptions); `flow()`'s local `$stated` c ×2 |
| `Facts/ScopePass::stage` ×3 | the owner's facts | local `$staged` | one call | a |
| `Facts/Structure::knows`, `chainOf` | node of the body | `$statementOf` | body | a: `holds()` |
| `Facts/VariableEffects::effectsIn` ×2, `closuresInWrittenPlaces` ×2 | statement | `$ranges` | body | b: the body (`$node`) |
| `Facts/VariableEffects::conditionOf`, `decidesLoop`, `flow`, `objects` | node, assumptions | flow data, `$terminatedFlows`, `$objects` | body | a |
| `Facts/VariableEffects::callOf` ×2 | call node of the body | `$callsByNode` | body | a: the call keeps its node, `===` |
| `Facts/VariableEffectsBuilder::*` ×27 | node of the body, `Doc` | the builder's maps, handed to `VariableEffects` | body | b: the body walked |

No call is d or e; the counts per class are the test's.

## Output order

No id orders output. Where a map keyed by ids is iterated, its order is the order of insertion, the order of the walk:
`AssumedOutcomes::split()` (first occurrence), `ScopePass::stage()` (`array_values()` of `$staged`), `ObjectFlow`'s
`$events` and `$sites` (a site's number is its first occurrence, not its id). Sorted outputs sort by file positions
(`ScopeFacts::digest()`, `Assumptions::digest()`) or by sequence numbers (`TraceDump`).

## Holders that are easy to miss

- `DeclarationMemo` (a): the consumer's memo lives for the process and is keyed by an expression and its body. Keeping
  only the expression is not enough: a body freed after a release, and one created later taking its id, would get the
  freed body's answer for a shared expression (a trait method's statements under another clone, an entry frame's empty
  body of a driver). Both nodes are kept as `WeakReference`s and compared (`DeclaredClassesIdentityTest`); holding them
  would keep released bodies alive for the process.
- `DeclaredClasses::$assigned`, `CallableComposition::$assignedOnce` (a): a frame's body made by the driver
  (`new ClassMethod('entry')`) may be freed within a trace, so the entry keeps the body (`DeclaredClassesIdentityTest`,
  `ComposerIdentityTest`).
- `Composer::$driven` (b): the frame body and the call `invokeWith()`, `invoke()` and `fireEvent()` make for the driver
  would be freed when the call returns, while frame keys (`Frame::getCallSite()`, `activation()`), local names,
  `$synthesized` keys and the recording name them by id for the rest of the trace; `$driven` keeps them
  (`ComposerIdentityTest`).
