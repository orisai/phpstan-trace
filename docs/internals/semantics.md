Maintainer documentation; the user-facing guide is ../../README.md.

# General semantics

The core decides, once per body, what PHP does: what a statement writes and reads, which names hold one object, in
which order things run, which code is dead, where a path stops. Domains contribute models of code the core cannot
read and ask the core for the rest. The facts of one body are in `OriPhpstan\Trace\Facts` (classes below without a
namespace are there); the composer (`Compose\Composer`) follows the same rules across bodies. The measurements behind
the rules are in [semantics-measurements.md](semantics-measurements.md).

## Principles

- **The core owns general PHP semantics; a domain owns only its models.** A domain contributes what an unreadable call
  does (`CallEffects`, body models), include answers, event sources and what a condition's outcome tells it
  (`Compose\ConditionOutcomes`); it never decides a write, an alias, an order, a dead branch or a capture by walking
  syntax. Each package defining "a write" for itself gave disagreeing answers, some unsound
  ([the study](semantics-measurements.md#syntax-walks-of-a-first-run)).
- **No answer depends on which ran first; a certain finding is never wrong; a warm run computes nothing; unit tests
  assert counts, not time.**
- **What PHP does is the effect, never a look-alike.** A qualified `Foo\extract()` is a user function and has no
  effect; `call_user_func('compact')` reads nothing. A consumer locating such calls uses `VariableEffects::calls()`.
- **Every fact carries a tier and a reason.** `Tier::CERTAIN` (on every run reaching the point), `POSSIBLE`, `NEVER`;
  a `Reason` names the construct and its variant (`assignOperator:Concat`, `byReference:method`) on every effect, so
  selections can choose by construct. A tier means "given that the point runs": whether a branch runs is the control
  flow's question. A fact is never CERTAIN past an unread call, a scope access, an include or a spent budget.
- **Non-object values are not core semantics.** The core tracks objects; a string such as SQL text is a domain's.
  A value extension point is added only once a domain proves the need.
- **What PHPStan knows is taken from PHPStan** (types, narrowing, constant conditions, `never`, definedness, guarded
  reads, by-reference parameters and out types, `@return $this`, side effects, callables run now). The core computes
  what PHPStan has no public notion of: object identity, modification of an object through a call, effects across
  bodies, points and order within a statement, reaching writes.
- **Changing an existing answer.** An old definition moved onto the facts is first reproduced as a named selection
  (byte-identical, proven by a differential run over every body of the corpora); a precision change is reviewed as "at
  least as precise" with a differential report; an unsound answer is fixed in a change of its own, never reproduced.

## The facts of a body

`VariableEffects::of($body, ?int $phpVersionId)` builds the facts of a function, method, closure, arrow function,
property hook, or (`ofStatements()`) a list of top-level statements as a `{main}` function
(`VariableEffects::STATEMENTS_NAME`). One pass of its own (`VariableEffectsBuilder`) records the effects, the control
flow and the statement structure; every query afterwards is a lookup. The facts are an attribute of the body node
(of the first statement for a statement list), so they are shared by every consumer of one parse and released with the
AST; a shallow clone of a method sharing its statements (PHPStan's trait method per using class) maps to the same
facts (`sameBody()`). The analysed PHP version is an input: without one, an effect whose existence depends on the
version is POSSIBLE.

The facts are intra-body: linear in the body's size, no budget, no open question, a function of the node, the PHP
version, what was fed and the assumptions. Effects across bodies (a helper modifying its argument) are the composer's,
under its budgets and `Support\OpenQuestions`; a cut question or a spent budget leaves the consuming answer POSSIBLE.

### Variable effects

`VariableEffect`: kind, name (null: every variable, or a variable variable with its node), `Point` (0 is the entry
binding parameters and captures, then every node an effect happens at, in evaluation order), tier, reason, assigned
value, `getPlace()`, whether it is part of computing a written place (`isInWrittenPlace()`, the `$i` of `$a[$i] = 1`).

| Construct | Effects |
|---|---|
| parameter `$a`, `&$b`, `...$c` | at the entry: write / bind, `parameter` |
| `use ($x)` / `use (&$x)` | creating body: exposed, `closureUse:byValue`/`byReference`; the closure's entry: write / bind |
| arrow function | creating body: exposed per outer name its body reads (not its parameters, not `$this`); its entry: write |
| `$a` | read, `value` |
| `$a = e` | e's effects, then write `$a`, value e |
| `$a .= e`, `+=`, `$a++`, `--$a` | update |
| `$a ??= e` | guarded read, then on the branch taken the value and a write (CERTAIN there) |
| `$a[$i] = e`, `$o->p = e`, `$this->p = e` | read `$i` in the written place, write through `$a`/`$o`/`$this` |
| `[$a, $r[$i]] = e`, `foreach (… as [$a])` | write `$a`, write through `$r`, `list` |
| `foreach ($x as $k => $v)` / `as &$r` | write `$k`, write / bind `$v` |
| `catch (E $e)` | write, `catch` |
| `static $s`, `global $g` | exposed, `static` / `global` |
| `$a = &$b`, `[&$d]` | bind `$b` (`referenced`), bind `$a` (`reference`) |
| `unset($a)`, `unset($a['k'])` | unset / write through |
| `f($a)`, `$o->m($a)`, `C::s($a)`, `new C($a)` | read POSSIBLE, then at the call may-write POSSIBLE, `byReference:<kind>`; `f($a['k'])` a possible write through |
| `compact('a', ['b'])` | reads exactly `a`, `b` (nested literal arrays included); a non-literal argument reads every variable |
| `get_defined_vars()` | reads every variable |
| `$$n` | a read or write of a variable variable, POSSIBLE |
| `extract()`, `eval`, `include`/`require` | may-write every variable |
| PHP 8.5 `clone($o, [...])` | reads `$o` (and a variable passed as the properties), `cloneWith`; writes nothing (PHP-Parser parses it as a function named `clone`) |
| `isset($a, $b['k'])`, `empty($c)`, `$d ?? e` | guarded read of the root local |
| `func_get_args()` / `func_get_arg(N)` | a certain read of every parameter / of that one (the variadic from its position); `func_get_arg($i)` a possible read of each |
| a written place no local holds (`[$o->m()->p] = $x`, `C::$p['k'] = 1`, `unset(f()->p)`) | `STORE` with the place, no name |

A direct variable argument is a possible read at the syntax tier because a by-reference parameter does not read it
(`preg_match($p, $s, $m)`); the scope tier makes it exact.

- **Places.** `Place`: a base (a `Variable`, or what no local holds: a call's result, a static property's class, a
  temporary) and `PlaceStep`s outwards (offset, append, property, nullsafe property, static property), each with its
  constant key or the dynamic expression. A read carries the place of the fetch chain its local roots. Identity and
  local shapes key on the same `Place`.
- **Globals.** `globals()`: effects on variables of the global scope (`$GLOBALS['x']`, `$GLOBALS[$k]`, `$GLOBALS` as a
  whole, `global $x`); the local effects on `$GLOBALS` are separate.
- **Annotations.** `annotations()`: a `@var`/`@phan-var`/`@psalm-var`/`@phpstan-var` tag on any node the body evaluates, kind
  `annotated`, the type as written, at the one node PHP-Parser hands the comment to. A list of its own, not a read,
  because selections choose by kind and a new read would change them silently. Of several tags of a variable in one
  comment it is the one PHPStan takes. What it means (types the write after
  it, the variable before it) is the consumer's. `AnnotationCoverageTest` checks every tag of the corpus is listed once.
- **Declarations.** `declarations()`: named functions, methods of declared classes (anonymous ones included),
  closures, arrow functions and property hooks, in walk order, without the bodies nested in them; `Declaration::effects()`
  builds a body when asked. Closures of constant expressions (attributes, property defaults, class constants, enum
  cases, parameter defaults) are listed with `getConstantExpression()` and never walked as code: a parameter default
  (and a parameter's attribute) is the function-like's own, since it runs when the function-like is called; the rest
  is the declaring body's. A promoted property's hooks follow their constructor. `declarationsAt($start, $end)`: the function-likes holding
  a span of file positions, outermost first.
- **Calls.** `calls()`: every call site (`Call`): kind, node, callee, name, the function candidates in PHP's order
  (`N\f`, then `f`), the class of a static call or `new` (resolved; `self`/`static`/`parent` as written), arguments with
  their call-time syntax, first-class callables; in the order the calls run. Names are `NameResolver`'s; an unresolved
  name is taken in the namespace the walk is in.
- **Structure.** `structure()` (`Structure`): `chainOf($node)` the `StatementPosition`s from the body to a node,
  `isEarlierSibling()`, `loopAround()`, `tryAround()`, `closureAround()`.

**Scope access by name** (the compile-time rules of `Zend/zend_compile.c` and the 7.1 RFC forbidding dynamic calls to
scope introspection functions; checked on PHP 7.1, 7.4, 8.4, 8.5):

| Call | no version | 7.1–7.4 | 8.0 and later |
|---|---|---|---|
| `extract($a)`, `\extract($a)`, unqualified in a namespace | may write every variable | the same | the same |
| `Foo\extract()` | nothing | nothing | nothing |
| `parse_str($s)`, `mb_parse_str($s)` (one argument) | may write every variable, POSSIBLE | the same | nothing (`ArgumentCountError`) |
| `assert('$x = 1')` (code as a literal, interpolation or concatenation) | reads, may write every variable, POSSIBLE | the same | nothing (a string is a value) |
| `call_user_func('extract', $a)` compiled (fully qualified or outside a namespace, name not starting with `\`) | as `extract($a)`, `callUserFunc:extract` | the same | the same |
| the same, dynamic (unqualified in a namespace, `'\extract'`) | may write every variable, POSSIBLE | nothing (warning) | nothing (`Error`) |
| `call_user_func('compact')`, `call_user_func_array('compact', [])`, `call_user_func('assert', 1)` | nothing | nothing | nothing |
| `call_user_func_array('compact', $args)` compiled, arguments not literal | reads every variable | the same | the same |
| `$f = 'extract'; $f($a)`, `array_map('extract', …)` | not modelled | nothing (forbidden) | nothing (`Error`) |

An unqualified scope function in a namespace is taken as the global one; a namespaced function shadowing it is not
considered at the syntax tier.

**The old write checks as selections.** The core's three "assigned once" checks are named selections over the effects
(`Selection::assignedOnceAsCallableComposition()`, `assignedOnceAsDeclaredClasses()`, `writesAnyAsForeachUnrolling()`);
`SelectionDifferentialTest` runs them against the old walks (`tests/Unit/Facts/LegacyWriteChecks.php`) over every
body of the fixtures, `src` and `vendor`: the callable composition answers as its walk, the other two as theirs or
open, more certain only where the walk counted a scope function that writes no local (`compact()`,
`get_defined_vars()`, `extract(...)`, a two-argument `parse_str()`). The effects keep NEVER-tier look-alikes the old
checks count (a first-class `extract(...)`, a two-argument `parse_str()`, `unset()` of a place no local holds,
call-time `&` on no place, clone-with's may-write, `compact()`'s read of every variable with literal names).

A selection answers open wherever PHP may write the local (checked on PHP 7.4, 8.4 and 8.5): a catch binding it, a
by-reference argument of a function, method, static call or `new`, the source of `=&` or `[&$x]`, an include, `eval()`,
`extract()` or a one-argument `parse_str()`. `DeclaredClasses` takes a by-reference argument from the callee's
declaration (a function by its candidates in PHP's order, a method of the receiver's declared class, the constructor of
a named class; `new static` of a class that is not final is open): an override cannot change how a parameter is
passed (a fatal error since PHP 8.0; a warning on 7.x, which PHPStan reports as the non-ignorable `parameter.byRef`).
The unrolling is also open for a loop variable that is a reference anywhere in the body (`=&` either side, `global`,
`static`, a by-reference parameter, `use (&$x)`): any call or write may write it. What does not write the local: `++`
and `--` of an object (a no-op on 7.x, a `TypeError` on 8.x; `null++` is 1, which no receiver of a class is), a
closure's own local, a nested closure's `use (&$x)` of an arrow function's copy, a write through a property,
`clone($x, [...])`.

### Control flow

`VariableEffects::flow(?Assumptions)` (`ControlFlow`), built in the same pass. Blocks of effects run in order; each has
successors and, inside a try, the handler an exception goes to; a position is a block and how many of its effects
ran. Every statement and expression has a position before and after it. The syntax tier evaluates no condition (each
branch may run) and knows no never-returning call; [the scope tier](#the-scope-tier) decides both.

| Construct | Flow |
|---|---|
| order inside a statement | left to right; an assignment's right side before the store, a destructuring's value before its targets, receiver before arguments, a by-reference write-back after the call; a local used directly as an operand of a binary operator is read when the operation runs (`$x + ($x = 5)` is 10; not for `&&`, `\|\|`, `??`, `and`, `or`, `\|>`); in a fetch chain the local and the offsets that are locals are read after the other offsets (`$a[($a = …) ? 'k' : 'k']` reads the new `$a`), in a written place after the right side (`$b[$i] = ($i = 2)` writes key 2) |
| `&&`, `\|\|`, `and`, `or`, `??`, `?:`, ternary | each right operand or branch on some runs |
| nullsafe | on null the rest of the chain is skipped |
| `assert()` | its call and arguments on a branch (`zend.assertions` may compile it out) |
| if / elseif / else | each condition after the earlier ones, its arm after it |
| switch | the subject once, a local subject re-read at each comparison (`switch ($x) { case ($x = 2): }` matches); cases in order, fall-through, default after all comparisons |
| match | as switch; one arm's body; no default arm: `UnhandledMatchError` |
| while, for | the condition before every iteration, a `for`'s step between; `for` without a condition leaves only by `break` |
| do-while | body first, condition after each iteration |
| foreach | subject once; key and value written at each iteration's head; zero iterations possible |
| break / continue n | to after / to the condition (a `for`'s step) of the n-th loop or switch, through the finally blocks between |
| return, throw (statement or expression), exit | end the path; return and throw through the finally blocks, exit not ([exits](#an-exit-is-never-caught)) |
| try / catch / finally | [Throws, catches, exits and terminations](#throws-catches-exits-and-terminations) |
| `goto` | the body is open: every answer POSSIBLE |
| closures, arrow functions | created only; their bodies are flows of their own |

Queries take a node (before or after it) or a point:

- `reachingWrites($at, $name, ?Assumptions, bool $throughs)`, `reachingWritesBefore($effect)`, `reachingWritesAtExit()`
  (every way the body ends), `reachingWritesAtStop(StoppingPoint)`: the writes that may be the last before the point;
  a `ReachingWrite` of null is "undefined at the entry".
  - A write (certain, or on its branch), an update, an unset, a bind, `global`, `static` replace; a may-write, a
    possible write, an effect on every variable and a variable variable's write add; NEVER-tier effects do not happen.
  - A write through an undefined variable defines it (`$a[] = 1`); through a defined one it modifies the value an
    earlier write gave, which still reaches. With `$throughs` the modification is listed after the write it modifies
    (`isThrough()`), and the only base write on every path is CERTAIN (`$seen = []; $seen[] = $x;`: the write CERTAIN,
    the append POSSIBLE). A base write is a write, a may-write, an assumed write or a write through that defined an
    undefined variable.
  - CERTAIN only for the sole reaching write, never when the variable is bound by reference anywhere in the body (`=&`
    either side, `global`, `static`, a by-reference parameter, `foreach` by reference, `use (&$x)`: a call may change
    it) or the body has `goto` (`getPartial()` says why). The identity facts refine by-reference bindings; `flow()`
    keeps them POSSIBLE everywhere so its answers stay simple and sound.
  - `getUndefined()`: whether the variable may be undefined there.
- `reaches($from, $to)`: whether `$to` runs after `$from` on every path ending the body, some, none (an exception the
  body does not catch is not a path: "given the calls return").
- `ranBefore($earlier, $at)`, `changedBetween($from, $to, $name, $throughs, ?Assumptions)`, `runs($node)` (NEVER in a
  dead arm or after a stopping point).
- `stoppingPoints()` (`StoppingPoint`): the end, each return, throw, exit and never-returning call, with how surely a
  catch of the body takes it (`getCaught()`) and whether it runs (`getRuns()`). Consumers drop findings at a stopping
  point the facts prove unreachable (`getRuns()` NEVER).

Reaching writes are solved over the blocks that may change the variable and those where such writes meet
(`BlockJoins`: the dominator tree of the body and the frontier of each block); any other block gets what the nearest of
them above it leaves, so neither the time nor the memory of a variable grows with a body that does not name it. A block
exceptions leave has a second node, which gets the writes before and after its effect. An assumption about other
variables only changes no answer, so it computes none again (`Assumptions::names()`).

An answer does not name the variable, so variables the same writes reach share one (in a script with many includes, most
of those it does not write). A flow keeps a bounded number of states and answers and computes a dropped one again.

Reaching writes are computed once per variable (`ControlFlow::reachingComputed()`); 450 queries after the build visit
no syntax (`ControlFlowTest::testTheStructureIsBuiltOnceAndQueriesWalkNoSyntax`). `ControlFlowDifferentialTest` runs
generated bodies for every input and compares the observed writes and markers with the answers
([measured](semantics-measurements.md#the-facts-differential-tests)).

### Assumptions

`Assumptions` (immutable) is what a consumer knows that the syntax does not show. `with($operation, $name, $tier)` for a
call, `new`, include or eval replaces that operation's own effects on the variable (CERTAIN replaces what reached,
POSSIBLE adds, NEVER removes; a `ReachingWrite` of an assumption names the operation, `getAssumedAt()`).
`withCall($node, CallEffect)` and `withCallEffects($body, CallEffects)` state what a call, `new` or clone does;
`withCatches(CatchResolver)` decides catches by class. Answers are memoised per assumptions object; `digest()` (the
operations by type and position, names, tiers, call effects, the sources' fingerprints) keys stores. A node that is no
operation of the body is refused.

### The scope tier

`VariableEffects::scope()` (`ScopeFacts`): the answers PHPStan's walk of the body feeds, a view over the unchanged
syntax tier. With nothing fed it answers as the syntax tier. `ScopeFacts::effects()`, `flow()`, `objects()`,
`conditionAt()`, `loopAt()` answer at the scope tier.

| Fed | Syntax tier | Scope tier |
|---|---|---|
| a by-value parameter (or an argument no declared parameter takes) | read POSSIBLE, may-write POSSIBLE | read CERTAIN, may-write NEVER |
| a by-reference parameter with an out type (`@param-out`, stub or signature map, a parameter-out extension) | the same | read NEVER, write CERTAIN |
| a by-reference parameter without one | the same | read NEVER (creates the variable) or CERTAIN (reads it, `sort()`), may-write POSSIBLE; the call defines the variable (PHP creates it as `null`), the writes before it still reach |
| a write through a place (`f($a['k'])`) or a store | write through / store POSSIBLE | as the write above |
| a call that never returns (an explicit `never`) | the path goes on | [exits or throws any class](#a-call-that-never-returns-exits-or-throws-any-class) |
| a condition always true or false | — | the edges of the impossible outcome removed |
| an unresolved callee, an unpacked argument, a first-class callable, a partial application | — | unchanged |

- **Monotone and order-independent.** Feeding refines only what the syntax tier left POSSIBLE; a CERTAIN or NEVER
  syntax effect is never changed. Two answers for one call join (`CallScope::join()`, commutative and associative): a
  disagreeing tier becomes POSSIBLE with reason `scopeDisagreement`, a condition fed true and false is undecided. Every
  answer is a function of the set fed, never of the order or of which consumer fed it (`ScopeFactsTest`).
- **Parameters PHPStan models without an out type stay POSSIBLE** (`sort($a)`, `end($a)`, `array_push($a, …)`): `end()`
  does not change the value, so the tier cannot tell. A consumer wanting the write certain states it through
  `Assumptions`, deciding from `ArgumentScope`'s separate facts: `getPassing()` (`BY_VALUE`, `CREATES_VARIABLE`,
  `READS_ARGUMENT`), `getOutTypeSource()` (extension, `@param-out`, built-in; PHPStan's precedence), `isWrittenBack()`.
- **Written back.** PHPStan has no public way to tell an argument was written back (`SideEffects::writesParameter()` is
  the declaration, `passedByReference()` cannot tell `sort()` from `settype()`); the internal `VariableAssignNode` it
  emits for every `createsNewVariable` parameter and the built-ins it models (`sort()` family, `array_push()`,
  `array_pop()`, `array_shift()`, `shuffle()`, `array_splice()`, `array_walk()`; not `end()` or `reset()`) is read by
  one internal adapter, `WriteBackAdapter`, and paired by node identity (`ScopeFacts::feedWriteBack()`).
- **Dead arms.** The builder labels every edge a condition's outcome takes: `if`/`elseif`, a ternary (full and short),
  the left side of `&&`, `||`, `and`, `or`, `??` (set and not null: the right side is dead), a `while`'s, `do-while`'s
  and `for`'s last condition, a `match` arm (identical to the subject), a `switch` case (loose equality). The scope
  tier removes the edges of an outcome never taken: writes in a dead arm reach nothing, a `never` call inside one ends
  nothing. `instanceof` is a condition like any other. Not decided: nullsafe short-circuits, `??=`, and a `for` with
  an initialisation's first iteration (no public node carries the scope after it). `assert()` has nothing to decide:
  whether it runs is `zend.assertions`, a runtime setting; the code after it is entered on its condition true, as
  PHPStan narrows ([branch outcomes](#branch-outcomes)).
- **Loops that run.** A `while` is decided at its statement's scope, a `for` only without initialisation, a `foreach` by
  `isIterableAtLeastOnce()`. A loop that never runs loses the way into its body; one whose first iteration surely runs
  gets, in the scoped flow only, a copy of its head blocks for the entry whose way past the body is removed (a position
  in a copied block stands for the copy's too). A condition decided for every iteration (`while (true)`, `do … while
  (false)`) removes its edges everywhere.
- **The PHPDoc rule.** As PHPStan's `ConstantConditionRuleHelper`: the native decision (`getNativeType()->toBoolean()`)
  is CERTAIN; one only PHPDoc types make is used by `flow(true)`. A function's result is native only by its declared
  return type (`is_int($i)` of a native `int $i` is PHPDoc-decided: type-specifying extensions are not native). The
  default follows the project's `treatPhpDocTypesAsCertain`, given to `orisai.trace.scopeFeed` and handed to every
  body it feeds; the explicit flag stays for tests and consumers wanting one tier; facts no configured feed fed answer
  by native types.
- **Asking.** An answer is a function of what was fed when it is asked; a query mid-walk sees the parts not reached yet
  at the syntax tier (sound, less precise). Feed the whole walk, then ask: `ScopeFacts::complete()`/`isComplete()`
  mark it, `ScopeFeed` at PHPStan's return statements node of a function-like; a file's top level has no such node in
  PHPStan (`FileNode` comes before the walk, `ExecutionEndNode` and the return statements nodes end function-likes
  only), so its consumer calls `ScopeFeed::completeFile($stmts, $facts)` when its walk returned: the facts of exactly
  these statements (`ofStatements()`) and the closures and arrow functions they declare; the functions and classes
  they declare are bodies of their own.
- **Store keys.** `isScoped()` and `digest()` (what was fed, by file positions and canonical keys) are part of the key
  of anything stored from scope-tier answers, beside `Assumptions::digest()`; the dependents salt every core source,
  so the facts' format moves the keys with the code.

**The feeder.** `ScopeFeed` (service `orisai.trace.scopeFeed`, autowired, one per process) `feed(Node, Scope,
VariableEffects)` from a rule, collector or callback the consumer already runs: the body's own calls (PHPStan's
first-class callable nodes stand for theirs), each condition at its own expression node (the scope it is evaluated in),
loops, write-backs, clones. Every condition reached is fed, decided or not, so two contexts disagreeing join to
undecided. It uses PHPStan's public API only, apart from `WriteBackAdapter`.

### The scope pass

`ScopePass` (service `orisai.trace.scopePass`) runs a whole walk of a body (`ScopeWalk::walk(callable $visit)`, the
caller's) through the feed, the closures it declares included, and completes them; a body complete in the context is
skipped. `stage($facts, $walk, $context, $observe)` walks once, `$observe` seeing every node first (a consumer's own
collection), and feeds a scope tier of its own that enters the facts only on `ScopeStage::keep()` (a join, then
completion and dependencies): a walk an open question cut is provisional and not kept, so no provisional answer reaches
a body's facts. `run()` is `stage()` then `keep()`.

- **The walk.** PHPStan has no public way to walk a body it is not analysing, so one internal adapter,
  `NodeScopeWalk`, does (`NodeScopeResolver::processStmtNodesInternal()`, `processFileNodes()`, `ScopeFactory`,
  `MutatingScope::toWalkScope()`, `ExpressionResultStorage`, node gatherers suspended); `ScopeWalks` (service
  `orisai.trace.scopeWalks`) makes one for a method (`ofBody($file, $method, $classLike, ?$usingClass)`, a trait method
  renamed and re-scoped by the using class's alias as `TraitUseHandler` does), a function, or a file's top level
  (`ofFile()`). `walk()` returns the files it depended on (`DependencyResolver::resolveFileDependencies()`, sorted,
  the body's own left out), null when PHPStan threw; `ScopePass` returns them, accumulated per body
  (`ScopeFacts::dependencies()`), for the consumer's result cache.
- **Trait methods.** PHPStan analyses a trait method once per using class; the facts of the method are fed from each.
  The joined tier (what an asker not knowing the class reads) is the join of every context fed so far, whatever the
  order; `ScopeFacts::inContext($class)`
  is the tier one class's walks fed alone, null until a walk completed the body there (`''` a body's own context).
- **AST lifetime.** The facts and the scope tier live on the body node, so a consumer parsing an AST itself must keep
  the node objects as long as it asks, never share one node between two sources, and feed and ask with the nodes it
  walks (a deep clone is a body of its own; a shallow clone sharing statements is the same body).
- **Cost.** A pass feeds one node per node PHPStan visits (`ScopePass::passes()`/`fed()`), about PHPStan's own walk of
  the body ([counted](semantics-measurements.md#scope-pass-cost)).

### Object identity

`VariableEffects::objects(?Assumptions)` and `ScopeFacts::objects(?Assumptions, ?bool $phpDocTypesAsCertain)`
(`ObjectFacts`): one forward pass over the control flow to a fixpoint (`ObjectFlow`, internal), then a pass recording
the state before every position and the events; queries are lookups and never evaluate syntax. The state per path:
the objects each variable may hold (`-` for no object or undefined), the known elements of arrays (literal keys, `*` the others), objects' fields (unlisted: unknown), escaped objects,
reference groups, variables bound outside, closures' by-reference captures.

| Construct | Identity |
|---|---|
| `new C` | a new object (`LocalObject::NEW`) of the site; when the site runs again the earlier one becomes the site's summary (`*`, never one object), so `$keep = $o` before the next `new` is no must-alias |
| `$this`, a parameter, a captured variable | from outside (`THIS`, `PARAMETER`, `CAPTURED`), escaped from the start; it stands for the value whatever it is |
| `$b = $a` | the same set; branches join to the union, CERTAIN only for one object on every path |
| a call's result | unknown identity (`RESULT`, escaped) unless the `CallEffect` says: the receiver, argument N, a new object (`FRESH_RESULT`), a copy (`COPY`), copy or receiver, a child the receiver holds (`CHILD`), no object |
| `$a = &$b`, `foreach (… as &$v)`, `$a = &$o->p` | one group: a write of either writes both (strong when the group is certain); bound to a field, a write writes the field |
| `global`, `static`, a by-reference parameter, `use (&$x)` inside the closure | bound outside (`OPAQUE`), rebound by every call that may run unknown code |
| `use ($x)`, an arrow function's capture | the closure (`CLOSURE`) holds the captured objects as fields (`use:x`) and `$this` unless static; it escapes them when it escapes |
| `use (&$x)` in the creating body | only a call running the closure rebinds `$x`; once the closure escapes, every later unknown call may |
| `$o->p = $v` | a WRITE event of every object `$o` may hold; the field replaced when `$o` certainly holds one non-summary object, else united; a dynamic name leaves it unknown; the value escapes with the holder |
| `$arr['k'] = $v` | on an array its element; on an object `offsetSet()`: a POSSIBLE modification running unknown code |
| `$x = $o->p`, `$arr['k']` | what the field or element holds; unknown: an object from outside, the same on the next read until something may change it |
| arrays | `$b = $arr` and `[...$arr]` share the objects; a nested array or one stored into a field escapes its objects |
| a method call | a CALL event of the receiver's objects with the `CallEffect`'s tier (default POSSIBLE, NEVER for a pure method); the receiver escapes when unknown code may run; `$f()` of a closure runs it, of an object is `__invoke()` |
| an argument | an ARGUMENT event (default POSSIBLE), escaped unless the call is pure; a closure argument runs now (default) or later (escaped) |
| a call running unknown code (default) | every escaped object an UNKNOWN_CODE event, every variable bound outside rebound |
| `return`, `throw`, `yield` of an object | RETURN event, escaped |
| `catch (E $e)`, `foreach ($unknown as $v)` | from outside (`CAUGHT`, `ITERATED`); iterating an object is a POSSIBLE CALL running unknown code |
| `include`, `eval`, `extract()` | unknown code; the variables they may write hold an object from outside |
| `goto` | open: anything anywhere |

A `LocalObject` is created by the body (`NEW`, `CLONE`, `COPY`, `CHILD`, `FRESH_RESULT`, `CLOSURE`) or comes from
outside (`THIS`, `PARAMETER`, `CAPTURED`, `RESULT`, `CAUGHT`, `ITERATED`, and `OPAQUE`: a value read from a place the
body does not follow, such as a field of an object from outside, a global or a variable unknown code may have rebound).
One from outside stands for the value whatever it is, possibly no object; a site's summary stands for the objects its
earlier runs created, never one object.

Queries: `identitiesAt($place, $at)` (`HeldObjects`: objects with tiers, `mayHoldOther()`, `single()`),
`mustAlias()`/`mayAlias()` per pair (groups are not transitive under may-alias; two objects may be one only when both
escaped and one is from outside), `eventsOf()`, `modificationsOf()`, `modifiedBetween($place, $from, $to)`
(`ObjectChange`: `getSame()` CERTAIN only when the place holds the one object at both points and its site does not run
again between; `getModified()`), `escapes()`, `discardedCopies()` (a copy-returning call used as a statement,
`$url->withHost('x');`: a fact, reporting it is a package's choice), `isOpen()`. An open body's place may hold
anything (`mayHoldOther()`, no object), a point no path reaches holds nothing.

Rules and their reasons:

- **A method call on a held object is a modification event**: an unknown method a possible one, a method PHPStan knows
  to be pure none; a domain's model says only how (what child, what clause).
- **A new object is unreachable from outside until it escapes**: an unknown constructor escapes its arguments and runs
  unknown code, not the object it builds; a constructor registering `$this` is rare and a model states it, while
  escaping every constructed object would make most locals escaped.
- **Offset and property reads are reads**: `offsetGet()`, `__get()` and hooks are no modification events; an offset
  write and iterating an object are.
- **`use (&$x)`, `global`, `static` and by-reference parameters are refined in the identity facts only**; `flow()` keeps
  them POSSIBLE everywhere.

### Call effects

`CallEffect` (immutable): the receiver's modification tier, each argument's, the result (`RETURNS_*`), a child the
receiver holds (`creatingChild(CallPayload)`, the payload keyed into the digest), each callable argument run now, later
or never, whether unknown code runs, terminations ([below](#terminating-operations)), the fields a clone's
`__clone()` replaces (`cloned([])` shallow, `cloned(['c'])`, `cloned(null)` unknown); `unknown()`, `pure()`, `join()`.
A domain's `CallEffects` (`effectOf(Call, VariableEffects)`, `fingerprint()`) answers per call. A consumer's
`Assumptions`/`CallEffects` win over the scope tier's defaults (`ObjectFlow::effectOf()`).

**The scope tier's defaults** (`CallScope::getEffect()`, fed by `ScopeFeed`):

- a callee without side effects (`hasSideEffects()` no: `@phpstan-pure`, PHPStan's pure functions) is `pure()`;
- a method of an immutable class (`isImmutable()`: `@immutable`, `@readonly`, `@psalm-immutable`; a readonly class)
  never modifies its receiver;
- a declared `$this` return returns the receiver;
- a pure or immutable method declared to return `static` or its own class returns a copy or the receiver, POSSIBLE both
  (also a pure `getSelf(): static` on a mutable class), unless its body or a model decides;
- `unserialize()` returns new objects;
- a clone of objects whose classes have no `__clone()` is `cloned([])` (`ScopeFacts::feedClone()`/`cloneAt()`).

**PHPStan's listed side effects** (`getSideEffects()`, `ScopeFeed::listedEffect()`, reason `sideEffects`) refine the
default for a callee the call binds:

- A list exists only for built-in functions and methods (`resources/functionMetadata.php`); user code gets
  `hasSideEffects()` only, so `$logger->log($x)` stays a possible modification whatever its body. `@param-out` and
  by-reference writes are listed only there.
- Only a callee no other code can replace is read (`ScopeFeed::boundByCall()`), since an override may have more
  effects: a function, the constructor of a named class (not `new static`), a static call of a named class (not
  `static::`), a private or `final` method, a receiver whose classes are all final, enums or anonymous. In a `closed`
  project a method no scanned subclass overrides is bound too (`Hierarchy\Finality`, reason
  `sideEffectsClosedProject`, [class-hierarchy.md](class-hierarchy.md)).
- A callee with a called parameter or a parameter declared `callable` is not refined: PHPStan's list leaves out what a
  handed callable does.
- A list of only output, I/O, reads of global state, time, randomness, sleeping, warnings and the named global states
  holding no objects is `pure()`; `exit` and `writes-global.session` (a session handler runs) are not among them.
  This is PHPStan's own reading for its pure functions, accepted although a warning may reach an error handler, I/O a
  stream wrapper and output an output buffer's callback (`ScopeFeed::OBJECTLESS_EFFECTS`).
- Otherwise the receiver is NEVER modified without `writes-this`, an argument NEVER without a write of its parameter;
  unknown code still runs.
- A dynamic side-effects extension may answer more widely; their registry is internal and not asked.

[Measured](semantics-measurements.md#listed-side-effects): no dependent's answer moved.

### Cloning

Every way an object is copied (`ObjectFactsTest`, `ScopeFeedTest::testPhpstanKnowsWithersFluentSettersAndClonesWithoutCloneMethods`):

| Variant | Decided by | Facts |
|---|---|---|
| `clone $o` | the core | a new `CLONE` object, `getSources()` the originals, fields copied (the same children); a CLONED event of the original (no modification); later writes of either do not reach the other |
| `__clone()` | syntax tier: unknown (each copied field may be replaced, unknown code runs); scope tier: no `__clone()`, an exact share; a body's `__clone()`: a `CallEffect::cloned([...])` from whoever reads that body (the core reads no other body) | `cloned(['c'])`: the copy's `c` a new object |
| PHP 8.5 `clone($o, ['p' => $v])` | the core | a new `CLONE`, fields copied, `p` replaced on the copy; the original keeps its own; a non-literal key leaves the copy's fields unknown |
| a wither (`$b = $a->withX(1)`: PSR-7, `UrlImmutable`, `DateTimeImmutable`) | `CallEffect` (`RETURNS_COPY`, receiver NEVER); scope tier: immutable or pure and declared `static`/its class | `$b` a `COPY` with the receiver's fields, each possibly changed; the receiver unmodified |
| a discarded wither (`$a->withX(1);`) | as above | `discardedCopies()` |
| the mutable twin (a setter returning `$this`) | `CallEffect` (`RETURNS_RECEIVER`); scope tier: a declared `$this` return | must-alias with the receiver, a CALL event |
| engine copies | the core | an array copy, spread and a by-value capture share the objects; `unserialize(serialize($o))` new objects at the scope tier |

The composer agrees: a clone is an allocation of its own per original's class at the clone site (`Values::cloneOf()`),
fields copied where the clone is assigned or returned (`Values::copied()`); clone-with stores the given values into the
copy (`Composer::cloneWith()`). A clone in another position (an argument) is the new allocation without copied fields.

## Throws, catches, exits and terminations

### Positions that may throw

Only a position that may throw leads into a try's catches; a quiet statement does not, so a catch does not see a
variable a literal write before it overwrote. `VariableEffectsBuilder::cannotThrow()` is a whitelist, sound by
construction: a plain variable (not `$this`) assigned or `??=` a literal, `true`/`false`/`null`, a written
`X::class`, or an array of these with literal keys; `$a = &$b`; `unset()` and `global` of plain variables; `static` of
plain variables with such defaults; an empty statement. It matches what PHPStan gives no throw point. Not on it: a copy of a variable (an undefined one warns and a
handler may throw), any constant (autoload), `static::class`, compound assignments, offsets, properties, conditions.
The accepted gap: overwriting or unsetting a variable may run a throwing destructor, which PHPStan does not model
either.

A position that may throw starts a block of its own with the throw edge; a block of quiet statements has none. The
effects of a try keep their own throw positions, so an earlier write still reaches the catches through a later
position. A clone is a position without an implicit throw of its own: it throws only where a `CallEffect` states it.
The scope tier uses the same rule (PHPStan hands no throw points per expression to a rule). PHPStan makes throw points
at calls (implicit unless typed), `new`, includes, `eval`, `yield`, a property fetch that may run a hook, an
`ArrayAccess` read, a `__toString()` conversion, `foreach` over a `Traversable`, `/` and `%`, a native-typed property
assignment, `match` without a default and `throw`; it ignores warnings an error handler turns into exceptions,
destructors and engine `Error`s.

`ThrowPositionsTest` pins the whitelist (31 statements); [measured](semantics-measurements.md#flow-rules-of-the-facts).

### Terminating operations

A consumer states that an operation (a call, `new`, a clone, clone-with, an include, an eval) never returns, through
`Assumptions::withCall()` or its `CallEffects`; `flow()`, `ScopeFacts::flow()` and `objects()` then end the path there,
nothing after it in its statement list running on that path. An operation in an arrow function's expression is not
cut. Without such assumptions `flow()` is unchanged (`TerminatingOperationTest`).

- `CallEffect::throwing(?array $classes, bool $orExit)`: always throws one of the classes (null: any), or exits with
  `$orExit`; stopping point of kind `throw` (`neverCall` when it may also exit). `exiting()`: always ends the script,
  kind `exit`, caught NEVER. Both decide catches (`decidesCatches()`); two join to the union of the classes, an exit if
  either may.
- `terminating(?string $class)`: never returns, without stating where its path goes: with a class a throw of it, decided
  by name; without one it may exit or throw any class, so a catch around it, even of `Throwable`, POSSIBLY takes it, and
  its block keeps its throw edge into every catch.
- A termination stating where its path goes takes its block's throw edge, and the "after" part of the edge of every
  block leading only to it: the positions between the previous effect and the operation throw nothing the operation
  does not.
- The composer asks a domain's `Compose\TerminatingOperations::throwsAt()` for the clones and includes of a statement,
  at their positions in it ([order within a statement](#the-order-within-a-statement)): a path leaves by a throw of each
  class answered (a name exact, a `ThrownClass` as given), a matching catch continuing; a call keeps
  `TraceHooks::terminates()`.

### An exit is never caught

PHP runs no catch and no `finally` on an exit (`ExitBehaviourTest`, `Fixtures/Exit/exit.php`, on the PHP running the
tests; checked on 7.4, 8.4 and 8.5). An exit's path goes to the body's exit only; its stopping point is caught NEVER.
The composer ends a path at an `exit` by `Compose\Flow::EXIT`, no `finally` run.

### A thrown class is exact unless stated with its subclasses

`ThrownClass::exactly()` / `orSubclass()` (`key()`: `X` or `X+`). A class a consumer knows was constructed (`new X`,
a vendor's `throw new X` it read) is exact; a class from PHPStan (a `@throws`, a `never` return, a thrown expression's
type, a dynamic throw type extension) is "or a subclass", because PHPStan's `ObjectType` always stands for subtypes;
an interface or abstract class is never exact. `CallEffect::throwing()` takes names (exact) and `ThrownClass`es; a class
stated both ways joins to "or a subclass".

A catch is CERTAIN only when every class thrown is the caught class or below it, NEVER only when PHPStan proves them
disjoint (an exact class not below the caught one), POSSIBLE otherwise; a union is decided per class; an intersection
given as its members is decided soundly, less precisely. The core reads no `getThrowType()`: a `@throws` bounds nothing
at run time (PHPStan's dead-catch rule trusts it as complete by convention; an `Error`, an override's own exception or a
subclass are still thrown), and an override may declare a wider type unless `exceptions.check.throwTypeCovariance` is on.

**Which catch is reached** is decided by a `CatchResolver` (`catches(ThrownClass, string $caught)`, `fingerprint()`):
given with `Assumptions::withCatches()`, `PhpstanCatchResolver` (`ObjectType::isSuperTypeOf()`, an unknown class by
name) at the scope tier, by name at the syntax tier otherwise (the class or `Throwable` CERTAIN, else POSSIBLE). The
composer decides its catches with `PhpstanCatchResolver` too (`Composer::catches()`).

**The route** (`VariableEffects::terminations()`, recorded per operation): through the tries around it from the
innermost, each catch some remaining class may be of is reached; a class surely taken no longer remains; a `finally` on
the way is entered and its end goes on outwards with the remaining classes; what remains leaves the body. `getCaught()`
is CERTAIN when every class is surely taken and it cannot exit, NEVER when no catch is reached.

### A call that never returns exits or throws any class

A function or method that never returns may exit as well as throw, and PHPStan agrees (a `never` return without
`@throws` is an explicit `Throwable` throw point; an always-exiting function is declared `never`). At the scope tier
each call the feed says never returns is routed as `throwing(null, orExit: true)` (`VariableEffects::neverReturning()`)
unless the assumptions state it: to the exit and to every catch around it until a catch of `Throwable`, through each
`finally`; caught POSSIBLE inside a try with a catch, NEVER outside. The composer splits the paths after a call declared
`never`, one `TraceHooks::terminates()` answers, a modelled boundary call declared `never` and an unread one into
`Flow::EXIT` and `Flow::THROW` (no class: every catch POSSIBLE, `Throwable` CERTAIN).

### One finally block for every way out

The facts build one `finally` block whose continuations are united: a path that returned may continue after the try,
and a termination's path goes on outwards from the block's end for every path through it. Sound, imprecise; a copy of
the block per way out is the fix once an answer needs it.

### The composer's catches

The composer enters a catch from every position of its try that may throw (`Composer::throwingAt()`), not only with the
paths the try started on, so a catch sees the state after an earlier call that a later one throws in, and a quiet
statement before the first throwing position counts as run.

- **Positions**: a `CallSite` (a call, `new`, a callable invoked), a `PropertyAccess` (a hook or magic method may run, a
  typed property may refuse), a `MagicCall` (`offsetGet()`, `__toString()`, `getIterator()`, `count()`), an
  `Ir\Operation` or `Ir\Assignment` that may throw, a statement `cannotThrow()` does not take (`Ir\Leaf::mayThrow()`).
  The paths before and after each leave by a throw of no class; nested branches, loops and tries of the body included,
  a catch's positions when the try has a `finally` or an outer try holds it.
- **By class**: a catch of `Throwable` takes a classless throw surely, any other may (a catch after `catch (Throwable)`
  is entered from no position); a throw of the code keeps its class.
- **Across bodies**: a position throws to every try open in any activation (`Composer::$open`), so a catch sees the
  half-way states of a body it called, through intermediate bodies and their `finally` blocks; a body entered with no
  try open anywhere drops its positions' throws as before. The call itself stays a position (it may fail before the
  body runs).
- **Out of the try**: a throw no catch surely takes leaves through the `finally` to the tries around it; past the
  outermost try open in any activation it is dropped, since outside a try a position's throw is not a path. A `finally`
  returning or throwing replaces it. The `finally` runs on each way out but an exit, once per pending class.
- **No stale class**: every way out joined into running paths drops the path variable `\0thrown`
  (`Composer::runningOn()`); a leaked class kept identical paths apart and decided later catches.
- **Bounded**: the paths entering a catch are the try body's `throw` bucket, joined as every way out of a node is, kept
  apart by a `PartitionedState` up to `Flow::MAX_PARTITIONS` (8).

[Measured](semantics-measurements.md#the-composers-catches): no dependent's answer moved; each core fixture change is a
state the runtime reaches that the old model missed, or one it cannot reach that the old model gave.

### The catch variable

The composer binds a catch's variable (`Ir\TryNode::getVariables()`) to `ValueId::UNKNOWN` on entering it: a path
carries only the thrown class, not the object. The facts write it at the catch's entry.

## The composer's flow rules

### Branch outcomes

`Compose\ConditionOutcomes::assume(Expr $condition, bool $outcome, Frame, PathState): ?PathState` (optional on a
domain's hooks) lets a domain refine a path by what a condition established, or refuse it (null: the outcome cannot hold,
the path does not enter). Hooks without it are never asked.

- **Where** (`Composer::entering()`, after the condition ran on the path): an `if`/`elseif` arm on its condition true,
  every later arm on it false (so `if (!$c) { return; }` leaves the rest entered on `$c`); a `switch` case on `$subject
  == $case`, a `match` arm on `$subject === $condition`, the default on each false; a nullsafe call on `$x !== null`;
  an expression branch's arms on the outcome they are entered on (`Ir\Arm::getAssumed()`: a ternary's condition, `&&`'s
  left true, `||`'s left false, `??`'s and `??=`'s per the [presence protocol](#presence-tests)); a loop's body and
  exits on its condition ([loop conditions](#loop-conditions)); the code after `assert()` on its condition true, as
  PHPStan narrows (a domain wanting the `zend.assertions` off view ignores it).
- **What the core splits** (`Compose\AssumedOutcomes`): `!$c` is `$c` the other way; `$a && $b` true is both true,
  false is two paths (`$a` false, or `$a` true and `$b` false, in evaluation order); `||`, `and`, `or` alike;
  `isset($a, $b)` is `isset($a) && isset($b)`; `$c == true`, `$c != false`, `$c === true` and the `false` forms are `$c`
  with the outcome (a strict comparison only for its true outcome). More than `AssumedOutcomes::MAX_SPLIT` (8) paths: the
  condition comes whole. Everything else comes whole (an assignment, a call, `instanceof`, a comparison).
- **Side effects**: the hook gets the expression after it ran, so the outcome is the value it had then; what a domain
  learns holds until the path changes what decides it, which the domain's own effects must undo.

[Measured](semantics-measurements.md#branch-outcomes): no dependent implements the hook yet.

### Loop conditions

A `while` loop evaluates its condition before each run and after a run ended or continued; a `for` runs its
initialisation once, its conditions (the last decides) before each run, its step expressions then the conditions after
each run; `for (;;)` leaves only by a jump; a `do` loop runs the body first and the condition after each run, after a
`continue` too; a `break` evaluates nothing; `continue 2` evaluates the outer condition (checked on PHP 7.4 and 8.4).

The composer follows it (`Ir\Loop::getStep()`, the same IR nodes as the condition before the loop, so a statement keeps
one identity and `MethodSummary::getLeaves()` lists it once): `TraceHooks::condition()` decides the condition per path
before the loop and after each run; a path it may hold on is a way into the next run (widening the entry, joining a
`ConvergingState`), one it may fail on leaves on it false; a throw or exit in the step leaves as anywhere. Sound: every
path PHP takes out is still a path; at least as precise: what is dropped is a path the domain proves cannot leave.
[Measured](semantics-measurements.md#loop-conditions).

### A foreach over known items runs once per item

A field added per item of a known array is added for certain only when the loop runs once per item.

- **The domain answers the items, the core unrolls** (`TraceHooks::iteratedItems()`): asked for any iterated expression
  but a literal of literal keys; a domain knows them scope-free or by PHPStan's type at the loop. Several arrays: the
  body runs once per item of each, and the paths join.
- **Only when** the body leaves early nowhere (no `break`, `continue`, `return`, `throw`, `goto`, `yield`) and writes no
  loop variable ([the selections](#variable-effects)); at most `Ir\Unrolling::MAX_ITEMS` (8) arrays of at most as many items. A call that may throw ends the
  path as anywhere.
- A destructured value variable is bound per variable at the literal keys leading to it; a computed or negative key or
  a by-reference item leaves the loop not unrolled.
- Items run as PHP builds the array: a key written again keeps its place and takes the later value, a numeric string
  key is the integer; a negative key is not unrolled (the next integer key depends on the PHP version).
- A value is an expression evaluating to the same anywhere (a literal, a class constant of a named class, an enum case,
  an array of them), else unknown.

### The order within a statement

`SummaryBuilder::calls()` lowers the effect-bearing subexpressions of a statement in PHP's order: `CallSite`,
`PropertyAccess`, `MagicCall`, expression `Branch`, `Ir\Operation` (a clone or include, after its operand),
`Ir\Assignment` (`=`, `=&`, compound; after its value and its place's fetches, before the call writing an `ArrayAccess`
offset or property returns), and a `Jump` for a nested `throw` or `exit`. Each is a position where the composer asks
the domain (`throwsAt()`, `Values::assignment()`) and, in a try, where a throw may leave (an include always, an
assignment unless `cannotThrow()` rules it out, a clone never). Asking at the statement's start judged a clone on the
state before an earlier call ran and handed a call the `$a` of before `$this->seen($a = new T(), $a)`.

PHP's order (PHP 7.4 and 8.4):

- operands and arguments left to right, then the operation; array items key then value; a named argument where written;
- `new C(f())`: the class looked up before the arguments, the constructor after them;
- an interpolated string converts each part before the next; `.` converts both operands after both are evaluated;
  `echo a, b` evaluates and prints each in turn;
- an assignment to a nested place evaluates the dimensions and the value first, then fetches the containers
  (`$o[i][k] = v`: i, k, v, `offsetGet(i)`, `offsetSet(k)`; `$o->a->b = f()`: f, then `a`); a compound assignment reads
  the place after the value;
- a list assignment: the value, then the targets left to right;
- `$a[$i] = ++$i` takes the key after the increment; `t($a = x, ...$a)` sees the new `$a`;
- a static property's class is autoloaded after the value, a dynamic class expression before it;
- a nullsafe call skips its arguments; a null receiver or an undefined function fails before the arguments; a throwing
  clone or nested `throw` stops the rest.

A statement holding an operation or assignment followed by another position, or inside an expression branch's arm,
is a split leaf (`Ir\Leaf::isSplit()`): its assignments apply at their positions, the leaf applies only the
statement's root assignment (`Leaf::getCompleted()`). A statement whose operation or assignment comes last
(`$x = f()`, `return clone $this`) is not split, which bounds the cost. What the IR does not order stays joined at the
statement's end: the exposure of a scope to an include, `eval()` or `extract()`, the callables it creates, the
observer. A nested `throw` or `exit` ends the paths taking it; an assignment in a `for` step or a `switch` case
condition applies where it runs. [Measured](semantics-measurements.md#order-within-a-statement).

### Per-position hooks

`Compose\PositionEffects` (optional on a domain's hooks): on the paths running each position of a split statement,
`assigned()` is told each `Ir\Assignment` where it completes (before the core writes the place), `called()` each call
written in the statement where it is made (after its operands and `beforeCall()`; `Ir\CallSite::inSplitLeaf()`), and
`splitLeaf()` replaces `leaf()` at the end. An assignment without a leaf (a `for` step, a `switch` case condition) goes
to `assigned()` only. A split leaf hands the domain only `Leaf::getCompleted()`, so nothing is applied twice; what a
domain takes at `called()` it must not read again in `splitLeaf()`. Calls PHP makes by itself and those of a closure
the statement creates are not told. A domain without the interface sees no change. `PositionEffectsTest` pins it;
[measured](semantics-measurements.md#per-position-hooks): reading a render at `called()`, not at the leaf, is what puts
a template variable and its render in PHP's order.

### Presence tests

`isset()`, `empty()`, `??` and `??=` test each element or property on the way (`offsetExists()`, `__isset()`, a get
hook) and read it (`offsetGet()`, `__get()`) only where the test held (PHP 7.4 and 8.4):

| Construct | Calls in order |
|---|---|
| `isset($o[i])` | i, `offsetExists(i)`; no read |
| `empty($o[i])`, `$o[i] ?? x` | i, `offsetExists(i)`, where true `offsetGet(i)`; `??`'s x where false or the read gave null |
| `$o[i] ??= x` | as `??`, then where it fell through x, `offsetSet(i)` |
| `isset($o[i][k])` | i, k, `offsetExists(i)`, where true `offsetGet(i)` and `offsetExists(k)` on it |
| `$o[i][k] ??= x` | the tests and reads, then x, `offsetGet(i)` again (the fetch for writing), `offsetSet(k)` |
| `isset($m->p)`, `empty()`, `??`, `??=` of a property | `__isset(p)`, where true (not for `isset()`) `__get(p)`, `??=` then x and `__set(p)` |
| `isset($o[i]->{f()}[k])` | every operand first, then the tests and reads outermost first |
| `isset($a, $b[j])` | each place in turn; j not evaluated where the first is not set |
| `isset(f()[i])` | the base as an expression, then i, then the tests |
| a declared accessible property | no call |
| a hooked property (8.4) | the get hook once, no magic; `unset()` fails |
| `unset($o[i][k])`, `unset($m->a->b)` | the operands, the containers' fetches, then `offsetUnset(k)` / `__unset(b)` |

The IR (`SummaryBuilder::tested()`) lowers the base, the fetches' operands left to right, then from the outermost
container in: the test (`MagicCall` `offsetExists`, `PropertyAccess` `ISSET`), and a two-arm `Branch` entered on
`isset($container[k])` true (the read, `offsetGet` or `PropertyAccess` `READ_SET`, and the next level) and false.
`isset()` stops after the last test; `??` and `??=` branch on `!isset($left)`, or `!isset($left) || $left === null`
where the last container may be an object (split by the core); `??=`'s arm holds the value, the fetches for writing and
the write. `unset()` ends with `offsetUnset()` or `PropertyAccess` `UNSET`. The `isset($left)` handed to
`ConditionOutcomes::assume()` is PHP's `isset()` of the place, so a domain refusing a contradicting outcome drops
exactly the impossible paths.

A container is taken to be an object unless it is an array literal, a scalar, or a request superglobal or an element of
one (`mayBeObject()`); there nothing is lowered. A `MagicCall` runs only where a path holds a traced object whose class
declares the method, and a branch whose arms change nothing joins back, so a domain learning nothing from a test does
not multiply its paths. Each test and read is a position that may throw. [Measured](semantics-measurements.md#presence-tests).

### Abstract methods join their implementations

In a `closed` project, a call the composer dispatches to an abstract method on the traced object or on a receiver of
known class runs the implementation of each concrete subclass `Finality::hierarchyOf()` lists (production subclasses,
hand-written test doubles when they count, anonymous classes and enums), resolved by reflection from the subclass and
dispatched as on an object of that class, and joins the paths. In an `open` project a subclass outside the scanned code
is not read, so the call stays as before (strict), as for components' subclass evidence.

- **Joins "opaque" too** (the call as before, `Composer::implemented()`) when a subclass's implementation cannot be
  told: an anonymous class (never reflected by name), a class PHPStan does not reflect or whose implementation is
  still abstract, a counted generated or unknown double; without one `mayOverride()` is not asked again.
- **As before**: an `open` project, no `Finality` (the default: `Composer::followImplementations()` not called), no
  hierarchy answer (vendor, a class not declared once), no concrete subclass, past `Composer::MAX_IMPLEMENTATIONS` (16).
  A model (`TraceHooks::models()`) still wins on another receiver; a non-abstract method a subclass may override runs
  its own body, `mayOverride()` deciding the override's arm.
- **Dependencies**: the answer's value dependency (`Finality::dependency()`, recorded once per class) comes with
  `Composer::getValueDependencies()` beside `getReadFiles()`; a dependent records both, so adding an implementation
  moves the hierarchy digest and editing one moves a read file.

`Compose\ImplementationsTest`; [measured](semantics-measurements.md#abstract-methods).

### Strong updates and fields

A store replaces only where it certainly writes the one place it names; every other store adds, for soundness.

- **A field store replaces** (`Values::assignment()`, `PathState::withFieldReplaced()`) when all hold: a plain `=` of a
  property named by an identifier; the receiver one id on the path, the traced object (`ValueId::ENTRY`) or an
  allocation whose `new` ran once on the path (`once`, not `many`); the object not escaped; the property declared on its
  class, non-static, without hooks, the class without `__set()` (which runs instead where the property is
  inaccessible or unset) (`Values::replaced()`). It stores the value as an assignment does
  (`Values::stored()`).
- **It adds** everywhere else: two or more ids, an allocation whose `new` ran again, a clone (one id for every clone a
  statement makes), a domain's object, `__set()`, a hooked or undeclared property, an escaped object. A static property
  and `unset()` keep what they kept.
- **The traced object's fields are kept** by the core: a store into `$this->f` and a promoted constructor parameter
  write `ValueId::ENTRY`'s field, read back in the same body, another method entered, a trait method or a closure bound
  to it that runs. A field read before any write is the domain's (`TraceHooks::value()`).
- **A field the domain names is the domain's** (`Values::isNamed()`): where `TraceHooks::value()` answers a read of
  `$this->f`, the core keeps nothing stored into it (the stored objects escape) and the read answers the domain's value
  alone, because both answers gave two names for one object at every read. A domain names a field the same way on
  every path, so store and read agree.
- **A body entered from outside starts from the state its driver hands**: the core adds no field the path did not
  write. A driver wanting the constructor's fields runs the constructor on the path first; what other ways in may have
  written meanwhile is the domain's to account for. Handing the constructor's fields to every entry would claim them
  where no path ran that code.
- **Escape** (`Values::handedOut()`, with every object reachable through fields): handed to an opaque call, an
  overridable method's arm, an unbound callable or an unread closure; exposed to an include; a reference taken to one of
  its fields; the traced object's abstract method running an unread implementation; stored where the trace keeps
  nothing (a static property, a field of an object whose fields are not kept or that escaped, a `global` or `static`).
  No later store into an escaped object replaces, since that code may store at any later point. A read of an escaped
  object's field answers what the trace saw stored, not also `ValueId::UNKNOWN`: that opened form shapes whose domain
  models every call. A modelled call does not escape.
- **Reference groups**: beside the possible group (`"\0ref:"` locals, united at joins), a group certain on every path is
  kept under a `PathState::MUST` local, intersected at joins and in a loop's fixpoint; an assignment replaces what its
  certain aliases hold and adds to its possible ones.
- **Marks** (`once`, `many`, `escaped`) live in the heap under `Values::OBJECTS`, united like fields at joins.
- **A loop joins the heap it enters with each run's**, so a loop moving values between fields ends.
- **Not changed**: array elements (a literal key already replaced, `ArrayLocals`), static properties, a dependent
  writing fields itself (`withField()` unites).

`Fixtures/Soundness/Fields.php`, `AbstractFields.php`, `HookedFields.php`; [measured](semantics-measurements.md#strong-updates).
