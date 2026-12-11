Maintainer documentation; the user-facing guide is ../../README.md.

# Object identity

`spl_object_id()` names an object only while it is alive: PHP gives a freed object's id to an object created later, so
a map keyed by the id of an object that was freed answers for whichever object takes the id next — rare, dependent on
the order of allocations, and wrong. (`MethodSummaries::of()` cached a summary by its node's id without keeping the node;
a short-lived node was freed and a node created later got its summary: fixed 2026-12-08, `MethodSummariesIdentityTest`.)

The rule: an object's id is used only within one process run and only while the object is provably alive. Each use is
one of

- **a** — the entry keeps the object (strongly, or a `WeakReference`) and compares it with `===` on read, or keeps a
  digest of everything the answer depends on and compares that;
- **b** — the map's owner holds the objects for the map's lifetime (the holder is named below);
- **c** — the map lives within a call that holds the objects, or is only looked up by objects alive when every entry
  was made.

Never allowed: **d** — nothing keeps the object alive while its id keys an entry; **e** — the id leaves the process (a
persisted cache, a stored answer, a message) or orders output. `spl_object_hash()` is not used: its value is the id.
`WeakMap` would key by the object itself, but it is PHP 8 only and `src/` runs on PHP 7.4.

`Unit\Architecture\ObjectIdentityTest` lists every `spl_object_id()` call of `src/` by file and method with its class
and fails on a call not listed (or listed and gone) and on any `spl_object_hash()`. A new call is classified here first.

The dependents keep their own tables: orisai/phpstan-nette `docs/internals/object-identity.md`, orisai/phpstan-spaghetti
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
| `Parse/SharedRichParser::claim` | first statement of a file | `$owners` | process | a: `WeakReference`, `===` |
| `Dispatch/DeclaredClasses::remembered` ×2 | expression, its body | `DeclarationMemo::$entries` | process (the consumer's memo) | a: both as `WeakReference`, `===` |
| `Dispatch/DeclaredClasses::assignedOnce` | body | `$assigned` | the hooks' (a trace) | a: entry keeps the body |
| `Compose/CallableComposition::isAssignedOnce` | frame's body | `$assignedOnce` | trace | a: entry keeps the body |
| `Compose/CallableComposition::createdInArguments` | call | `$createdByCall` | trace | b: summaries / composer memos |
| `Compose/CallableComposition::iteratedAs` ×2 | call site, synthesized call | `$iterated` | trace | b: summaries / `$synthesized` |
| `Compose/CallableComposition::releasedHanded` | handed expression | local name `"\0released:<id>"` | trace | b: summaries |
| `Compose/CallableComposition::resultOf` | call site | local name `"\0callee:<id>"` | trace | b: summaries / composer memos |
| `Compose/CallableComposition::runClosure` | closure | frame key `closure:<id>` | trace | b: `$callables` and summaries |
| `Compose/CallableComposition::runTarget` ×4 | call site, handed arguments | `$synthesized` key, local name, `$iterated` | trace | b: the site by summaries / composer memos, the arguments by the entry's call |
| `Compose/CallableComposition::storedCallables` | statement | `$storeSites` key | trace | b: summaries |
| `Compose/Composer::appendedHandlers` ×3 | handler expression, event call | local `$ownNodes`, local name set and cleared | one call | c |
| `Compose/Composer::callSite`, `deferred`, `calledBack` | call | `$iterated`, `$callbackCalls` | trace | b: summaries / composer memos / `$driven` |
| `Compose/Composer::escapingArguments` | argument value | local `$calledBack` | one call | c: looked up by the call's arguments, alive throughout |
| `Compose/Composer::handedToModel` ×4 | call, callback receiver, made call | `$callbacks` key, `$callbackCalls`, local `$calledBack` | trace / one call | b, b, b: `$callbacks`; c |
| `Compose/Composer::includeReach`, `program` ×2 | statement | `$includeReaches`, `$scopeAccess`, `$terminable` | trace | b: summaries (a summary's program) |
| `Compose/Composer::invokeClosure` | closure from the driver | frame key `closure:<id>` | trace | b: `MethodSummaries::$summarised` (`of()` before the body runs) |
| `Compose/Composer::magicAccess` ×2, `propertyAccess` | property fetch | `$magicAccesses`, `$hookCalls` | trace | b: summaries |
| `Compose/Composer::neverReturns` | call | `$neverReturning` key | trace | b: summaries / composer memos |
| `Compose/Frame::__construct` | the call entering the frame | `callSite`, hence `activation()` | trace | b: summaries / composer memos / `$driven` |
| `Compose/ValueId::result` | call | local name `"\0call:<id>"` | trace | b: as `Frame` |
| `Compose/AssumedOutcomes::split` | `PathState` | local `$distinct` | one call | c: dedup, first occurrence kept (order not by id) |
| `Debug/TraceRecording::*` ×10 | call | `$resolutions`, `$targetMethods`, `$entered` | trace (a dump) | b: as `Frame` |
| `Facts/Assumptions::with`, `withCall`, `withCallEffects`, `callEffectAt`, `tierAt` | operation, call | `$operations`, `$calls` | the value | a |
| `Facts/ControlFlow::knows`, `before`, `after` | node of the body | `$entries`, `$exits` | body | b: the body (`$node`) |
| `Facts/ControlFlow::in` | assumptions | `$reaching` key | body | b: `$assumed` (always passed through `assumed()`) |
| `Facts/ControlFlow::assumed`, `operationPositions` ×2, `indexOf` ×2 | assumptions, operation, effect | `$assumed`, `$operationIndexes`, `$indexes` | body | a |
| `Facts/ObjectFlow::*` ×10 (`discard` a) | node of the body | build state, `$calls`, `$sites`, `$events`, `$discarded` | one build | b: the body (`$facts`); `discard` a |
| `Facts/ScopeFacts::*` ×16 | node of the body, assumptions | `$calls`, `$conditions`, `$loops`, `$clones`, `$writeBacks`, `$callsByNode`, `$argumentsByValue`, `$flows`, `$objects` | body | a (`objects()`, `flow()` by the digests of the feeds and the assumptions); `flow()`'s local `$stated` c ×2 |
| `Facts/ScopePass::stage` ×3 | the owner's facts | local `$staged` | one call | a |
| `Facts/Structure::knows`, `chainOf` | node of the body | `$statementOf` | body | a: `holds()` |
| `Facts/VariableEffects::effectsIn` ×2, `closuresInWrittenPlaces` ×2 | statement | `$ranges` | body | b: the body (`$node`) |
| `Facts/VariableEffects::conditionOf`, `decidesLoop`, `flow`, `objects` | node, assumptions | flow data, `$terminatedFlows`, `$objects` | body | a |
| `Facts/VariableEffectsBuilder::*` ×27 | node of the body, `Doc` | the builder's maps, handed to `VariableEffects` | body | b: the body walked |

Counts: 130 calls; a 39, b 83, c 8; no d, no e. Before this audit (131 calls) d were `DeclaredClasses::frameKey()` ×2
(the memo's body), `DeclaredClasses::assignedOnce()`, `CallableComposition::isAssignedOnce()`, and the calls naming the
nodes made for the driver (`Frame::__construct()`, `ValueId::result()`, `runTarget()`, `TraceRecording`), fixed below.

## Output order

No id orders output. Where a map keyed by ids is iterated, its order is the order of insertion, the order of the walk:
`AssumedOutcomes::split()` (first occurrence), `ScopePass::stage()` (`array_values()` of `$staged`), `ObjectFlow`'s
`$events` and `$sites` (a site's number is its first occurrence, not its id). Sorted outputs sort by file positions
(`ScopeFacts::digest()`, `Assumptions::digest()`) or by sequence numbers (`TraceDump`).

## Fixed with this audit (2026-12-11)

- `DeclarationMemo` (d): the consumer's memo lives for the process; its key named the body by its id and only the
  expression was kept and compared. A body freed after a release, and one created later taking its id, got the freed
  body's answer for a shared expression (a trait method's statements under another clone, an entry frame's empty body
  of a driver). Both nodes are kept as `WeakReference`s and compared (`DeclaredClassesIdentityTest`); holding them
  would keep released bodies alive for the process.
- `DeclaredClasses::$assigned`, `CallableComposition::$assignedOnce` (d): keyed by a body's id without keeping it; a
  frame's body made by the driver (`new ClassMethod('entry')`) freed within a trace gave its answer to a body taking its
  id. The entry keeps the body (`DeclaredClassesIdentityTest`, `ComposerIdentityTest`).
- `Composer::invokeWith()`, `invoke()`, `fireEvent()` (d): the frame body and the call made for the driver were freed
  when the call returned, while frame keys (`Frame::getCallSite()`, `activation()`), local names, `$synthesized` keys and
  the recording named them by id for the rest of the trace. `$driven` keeps them (`ComposerIdentityTest`).
