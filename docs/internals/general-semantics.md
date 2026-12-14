Maintainer documentation; the user-facing guide is ../../README.md.

# General semantics in the core (study)

Study of 2026-11-30, no behaviour changed. Measured at phpstan-trace `854e254`, phpstan-nette `88e67ce7`,
phpstan-spaghetti `8bd60ee`. Class references without a namespace are `OriPhpstan\Trace\…` (this repository),
`Nette\…` is `OriPhpstan\Nette\…` (`phpstan-nette/src/`), `Spaghetti\…` is `OriPhpstan\Spaghetti\…`
(`phpstan-spaghetti/src/`). Methods are named, never lines (lines rot).

## The owner's direction

On finding that every package and domain defines "a variable write" for itself (2026-11-29/30):

> "To make reads and writes of variables consistent and to track local shape references and modifications to them,
> this should be generalized in the tracing."

> "This might be the very reason why shared walk pays off so little. Things like 'this is write', 'this is read',
> 'this is part of another object referenced locally', 'this is in a condition branch', 'this condition branch is dead
> and won't ever run' and similar should be generalized and extensions only make them understand code that is
> otherwise not analysable."

Rulings that bind every proposal below:

- no answer depends on which ran first (phpstan-nette design rulings, "No answer depends on which ran first",
  2026-11-28);
- a certain finding is never wrong;
- a warm run computes nothing;
- unit tests assert counts, not time;
- per-process trace reuse and its two designs (reusing provisional answers across generations; forking the composer
  after a constructor) are deferred until this is settled: "We can do both together once other work is finished";
- "local answers in general should carry the shape (and further modifications of it, for referenced objects that are
  mutable and not cloned)" (2026-11-29);
- a clone becomes exactly its own object, a core change (today the ruling "Local answers carry the shape" says "a
  clone is a new identity the trace does not follow").

## Summary

**The ten findings that matter most** (details and examples in section 1):

1. **No single definition of "a write" exists anywhere, the core included.** The core alone decides writes in six
   places that disagree (`Compose\Values::assigned()`, `Summary\SummaryBuilder::writesAny()`,
   `Compose\CallableComposition::isAssignedOnce()`/`writesOtherwise()`, `Dispatch\DeclaredClasses::assignedOnce()`/
   `writes()`, `Compose\Composer::environment()`, `Compose\ArrayLocals::allowed()`); phpstan-nette adds about
   twenty more, phpstan-spaghetti seven plus six it does not document. The by-reference argument alone has about
   eight definitions in phpstan-nette, four lists of "functions reaching the scope by name" exist in spaghetti and
   seven in nette (section 1a).
2. **`catch (E $e)` is a write nobody in the core sees** (`TryNode` carries the types only, `Composer::tryNode()` binds
   nothing): `$e = $form; try { x(); } catch (E $e) {} $e->addText('a');` adds to `$form` in the trace.
3. **A clone is the original object** in the core (`Values::of()` returns the original's allocations; PHP 8.5
   `clone($o, [...])` even stores the "with" properties into the original's fields, `Composer::cloneWith()`), while the
   component tree adds a copy id (`Nette\NetteTracing\ComponentTree\ComponentTreeTraceHooks::cloned()`), the attachment
   domain treats it as the original and the add extractor takes the original's origin.
4. **Field stores and reference groups never replace** (`PathState::withField()` unites; `Values::toLocal()` unions
   into the reference group): `$o->f = $a; $o->f = $b;` holds {a, b}. `$this`'s own fields are not kept at all
   (`Values::holdsFields()` is false for `ValueId::ENTRY`), so every domain handles `$this->p = …` itself.
5. **"Before", "between" and "after" are decided by byte offsets in at least 23 files (83 comparisons)**, blind to
   loops and branches: `Nette\Forms\Rule\ReadPoint` (13), `Nette\Forms\Tracing\TracedFormShapes` (14),
   `Nette\Forms\Component\ValuesOrigin` (6), spaghetti's `Rule\IncludeDefinedVariableRule::readsAfter()`. The core
   offers no "reaches"/"between" query; its only point query is `PathObserver::reached()`, one observer per composer
   (forms' `BodyPositions`).
6. **The core never asks PHPStan whether a branch is dead.** Conditions go only to `TraceHooks::condition()`
   (`Composer::branch()`), each domain re-derives a boolean algebra (`Nette\NetteTracing\NetteModel::condition()`,
   `ComponentTreeTraceHooks::condition()`, `AttachmentTraceHooks::condition()`), loop conditions are never asked and
   evaluated once before the loop (`SummaryBuilder::statement()` puts a `while`/`for` condition before the `Loop`
   node), so `while (false) { $f->addText('a'); }` adds `a` as possible and a call in a `while` condition runs once.
7. **Assignments outside an expression statement or a `return` are invisible to the core** (`Ir\Leaf::getAssignments()`):
   `echo $a = new X;`, a `for` step, a `switch` subject, `foo($x = new A, $x)`; nested `throw`/`exit`
   (`$v = $x ?? throw new E();`) end no path.
8. **A closure's by-value capture is taken at three different points in the core alone** (at creation for a stored
   callable `CallableComposition::created()`, at the call for a literal argument `Composer::captured()`, "any
   assignment of the body, nested closures included" for a dead frame `Composer::environment()`); PHP captures at
   creation. Domains add three more (extractor: every outer origin; forms' local answer: the form at body exit;
   `Nette\Latte\Bridge\Tracing\AssignedValueTyper`: the whole-body type).
9. **Measured: library syntax walks visit 24.5 times as many nodes as the analysed code holds** on a first run of the
   profiling application (6.26 M node visits for 255,569 analysed nodes; core trace walks add 1.85 passes, PHPStan's
   own analysis is one), and only 0.53 passes on a cold run with the stores kept. 4.0 of the 24.5 passes are the
   core re-deriving syntax per question inside the walk (`DeclaredClasses::assignedOnce()`/`capturesByReference()`),
   4.9 the core's own summary and per-leaf re-walks, 5.3 domain per-body/per-read walks, 10.2 domain per-file indexes
   (section 4).
10. **The shared walk of trace-extraction.md section 3 would save at most 12 % of the core's body walks** (12,620 body
    walks → at least 11,106 if each body were walked as often as its busiest domain walks it): the walks repeat
    because forms enters the same bodies from 33 different states on average, not because several domains walk them.
    What a shared definition saves is the syntax the domains and the core re-derive inside and beside those walks:
    between 6 and 21 of the 24.5 passes (section 4). The owner's hypothesis holds for the second half, not for the
    walks themselves.

**The proposal** (section 3): a per-body `BodyFacts` the core computes once per body node and process from the
summary pass, with a scope tier fed by a PHPStan walk the consumer already runs (`ScopeSink`), exposing variable
effects per point, reaching writes, `reaches`/`changedBetween`, arms with PHPStan-decided reachability, stopping points,
local objects with their aliases and modification events, closure captures; tiers (certain / possible / never) and
reasons on every fact. A domain contributes `CallEffects` (what an unreadable call does: modifies, creates, returns
its receiver, runs or keeps callables, terminates), body models, include answers and event sources, and never walks
syntax.

**Migration** (section 5): one definition of the variable effects first, consumed inside the core by its own three
"assigned once" checks, then by spaghetti's visitors and nette's `ReadPoint`, each step byte-identical and pinned by a
differential run; then reaching writes and stopping points, PHPStan's dead arms, identity, clone, shapes; the deferred
reuse designs and the merged walk last; the query-builder domain as the first new consumer.

**Decisions for the owner** (section 6): ten, the first four: a method call on a held object is a core modification
event with a domain model per method and "unknown method = possible modification" (recommended yes); non-object
values (strings) only as a domain-provided value lattice, not core semantics (recommended); tiers on every fact
(recommended yes); spaghetti keeps the include graph, contexts and markers, the core takes the effects (recommended).

## 1. Inventory

Every place in the three repositories that decides something general about PHP for itself. Verified against the
code; the earlier inventories (phpstan-nette `docs/internals/variable-effects-inventory.md`, phpstan-spaghetti
`docs/internals/variable-effects-inventory.md`) are corrected where they are wrong (marked **corrected**). G marks
general PHP semantics (belongs in the core), D domain knowledge, G/D a general mechanism with a domain trigger.

### 1a. Variable effects

#### The mechanisms

Core:

| Id | Mechanism | Scope | Flow |
|---|---|---|---|
| C-val | `Compose\Values::assigned()`/`assignment()`/`toLocal()`/`referenced()`/`cleared()`/`untracked()` on `Ir\Leaf::getAssignments()` | per path, statement after the domain's `leaf()` | yes |
| C-unroll | `Summary\SummaryBuilder::writesAny()` (blocks a foreach unrolling) | loop body, closures excluded | no |
| C-once | `Compose\CallableComposition::isAssignedOnce()`/`writesOtherwise()` (a callable local "can be no other callable") | body, closures included | no |
| C-decl | `Dispatch\DeclaredClasses::assignedOnce()`/`writes()`/`capturesByReference()` (a local typed by its one assignment) | body, own closures separate | no |
| C-env | `Compose\Composer::environment()` (what a dead frame's local may hold for a late closure) | every plain `Assign`, nested closures included | no |
| C-arr | `Compose\ArrayLocals::allowed()`/`sealed()` (which array locals keep items) | body | no |
| C-scope | `Summary\ScopeAccess::of()` (`extract`, `compact`, `get_defined_vars`, `parse_str` any arity, `$$`, `eval`, include) | statement | — |

phpstan-nette (G unless marked): `Nette\Forms\Rule\ReadPoint::subtree()`/`boundNames()`/`changedBetween()`/`aliasOf()`/
`holders()`; `Nette\Forms\Component\ValuesOrigin::lastAssignBefore()`/`writtenBetween()`;
`Nette\Forms\Component\ContainerModel::isButtonParam()`/`resolveReceiverClasses()`/`paramClassForVariable()`;
`Nette\Forms\Analyzer\LocalVariableClassTracker::assignmentsTo()`; `Nette\Forms\Analyzer\WrittenValues::followed()`;
`Nette\Forms\Graph\PropertyFormAccess::bindsProperty()`; `Nette\Forms\Tracing\TracedFormShapes::reads()`/`writtenAt()`/
`captured()`; `Nette\Forms\Index\RegistrationRecognizer::localAliases()`/`paramBindings()`;
`Nette\Component\Adds\ComponentAddExtractor::computeVariableOrigins()`/`writtenArguments()`/`setElsewhere()`;
`Nette\Component\Adds\UntypedScope`; `Nette\Component\Tracing\StatementMentions::of()`;
`Nette\Component\Tracing\AttachmentTraceHooks::leaf()`/`assigned()`/`exactOf()`;
`Nette\NetteTracing\ComponentTree\ComponentTreeTraceHooks::stores()`;
`Nette\NetteTracing\ComponentTree\ComponentTreeModel::literalsOf()`/`definitions()`/`defines()`/`writes()`;
`Nette\Component\Tree\HandlerSenders::writes()`/`createdBy()`; `Nette\Component\Tracing\Events\EventAppendIndex::variableOrigins()`;
`Nette\Dic\Inject\CallInjectsIndex::classesOf()`; `Nette\Latte\Bridge\Tracing\AssignedValueTyper::assignmentsOf()`/
`variableType()`/`declaredOf()`/`captures()`; `Nette\Latte\Bridge\Tracing\TemplateEffects::arrayVariable()`/
`passedByReference()`; `Nette\Latte\Bridge\Tracing\TemplatePathResolver::assignedValues()`;
`Nette\Latte\Bridge\TemplateProperties\FileUses::collectVariables()`/`writeTargets()`; compiled templates:
`Nette\Latte\DeadCode\TemplateVariableReads::of()`, `Nette\Latte\Postprocess\ImplicitBindingPruner` (its own backward
liveness, D: generated code). Correct use of PHPStan's guards: `Nette\Latte\Rule\PathVariableRule`.

phpstan-spaghetti (top level of a file unless stated; spaghetti's ids):

| Id | Mechanism |
|---|---|
| W-syn | `Spaghetti\Summary\WrittenVariablesVisitor` (`mayWrite()`, closed over includes by `SummaryBuilder::closeOverIncludes()`) |
| W-typed | PHPStan's `VariableAssignNode` seen by `Spaghetti\Summary\SummaryBuilder::walk()` and `Rule\HeaderAssignmentCheck` |
| W-certain | `Spaghetti\Includes\SourceFacts::certainRegion()`/`mayReturn()` + `Summary\ByReferencePromise::promised()`, closed by `SummaryBuilder::writtenByFiles()` |
| W-reach | `Spaghetti\Typing\OutputWriters::mark()`/`writes()` (own write set, through `ArrayDimFetch` but not `PropertyFetch`, every direct variable argument a may-write) |
| IDX | `Spaghetti\Rule\IncludeDefinedVariableRule::indexOf()`/`readsAfter()` (reads and assignments by byte offset, every function-like its own body) |
| R-names / R-values | `Spaghetti\Summary\ReadVariablesVisitor::$names`/`$values` |
| R-req | `Spaghetti\Summary\SummaryBuilder::requireRead()` on PHPStan's `Variable` callback with PHPStan's guards |
| First | `WrittenVariablesVisitor::readFirst()`, `Spaghetti\Includes\IncludeReach::readsFirst()` |
| Assigned | `Spaghetti\Typing\SeedVisitor::assignedNames()` (D: header placement) |

#### Per construct

Cells name what the mechanism does; "—" means it does not see the construct.

| Construct | Core C-val | Other core | nette (main ones) | spaghetti | PHP | Class |
|---|---|---|---|---|---|---|
| `$a = e` | rebinds to e's ids; `UNKNOWN` when e may be an object and holds none (also `$a = $b` with `$b` untracked) | C-decl/C-once count it | all: write | all: write | write | G |
| `$a .= e`, `+=` | rebinds to nothing | C-unroll, C-once: write | `ReadPoint`: change; extractor, `TemplatePathResolver`: ignored (`$f .= '.latte'` keeps `/x`) | W-syn write; R-values read; First: read (correct) | read + write | G |
| `$a ??= e` | old ∪ new (`Values::of()`) | — | `AssignedValueTyper`: unknown | W-syn write, R-req guarded | guarded read + write on the null path | G |
| `$a['k'] = e` | ignored; disqualifies a kept array local (`ArrayLocals::allowed()`); `$this->p['k'] = e` is a field store into `p`; emits `offsetSet` | C-unroll: write of `$a` | `ReadPoint`: no write; `TemplateEffects::arrayVariable()`: a key (maybe unless top-level) | W-syn write of `$a`; **W-certain: never (corrected)**, `certainRegion()` keeps only `Variable`/`List_`/`Array_` targets; **R-req: not a read for `=` (corrected)**, PHPStan enters an expression assign | modification of the held array value, `$a` defined after | G |
| `$o->p = e` | modification: field union if `$o`'s id keeps fields; nothing for `$this` | — | `ReadPoint`, `ValuesOrigin::writtenBetween()`, `HandlerSenders::writes()`, `AssignedValueTyper`: **a write of `$o`** | W-syn write of `$o`; W-reach: no; IDX: a read of `$o` | modification of the object, `$o` unchanged | G |
| `[$a, $b] = e` | by key from a literal or kept array, else cleared | C-decl, C-once: write | `ReadPoint::writesOf()`: write, `changedBetween()`: **no change** | write of each; `[$r[$i]] = …` makes `$i` a W-syn write (wrong) | write of each target; `$i` read | G |
| `foreach ($x as $k => $v)` | write per run (iterated field, `iterated()` hook, else `UNKNOWN`); by ref: `UNKNOWN`, no reference | C-decl: write | `ReadPoint`: write, no change; `CallInjectsIndex`: ignored | W-syn write; not certain | write per iteration (by ref: bind) | G |
| `catch (E $e)` | **blind**, keeps the old ids | C-once: write; C-decl: blind | extractor: typed write; `ReadPoint`, attachment, `AssignedValueTyper`: blind; `TemplateVariableReads`: write | W-syn write (possible); W-typed yes | write of a new `E` on the catch path | G |
| `static $a`, `global $a` | cleared, untracked (later writes escape) | C-decl: **any** `static`/`global` makes every name "other" | extractor: unknown; `ReadPoint`: blind; `ComponentTreeModel::writes()`: any `Static_`/`Global_` | W-syn write; no W-typed node | bind to a static / the global | G |
| `$a = &$b` | reference group, a write unions into the others; a reference to a property, element or `$this` untracked | C-once: write of both | extractor: both unknown; `ReadPoint`: plain write; tree `stores()`: ignored | W-syn write of both; **R-req: `$b` not a read (corrected)** | bind; later writes of either change both | G |
| `$a++` | ignored | C-unroll, C-once: write | ignored except `ReadPoint` | W-syn write, outside the certain region | read + write | G |
| `unset($a)` | cleared, leaves its group | — | `ReadPoint`: changes **everything**; IDX: a read | W-syn write; certain | unset | G |
| `unset($a['k'])`, `unset($o->p)` | element: `offsetUnset` only; property: field kept | — | — | `unset($a['k'])`: W-typed yes (new row) | modification | G |
| by-ref argument | written back only from an entered first-party body, a plain variable to a non-variadic parameter (`Composer::referencedArguments()`); unread callee: handed, not rebound, `@param-out` never read | C-unroll: any `FuncCall` argument; C-once: any argument | about eight rules (table below) | W-syn: every argument of every call; W-typed: PHPStan's write-back; W-certain: promised (`ByReferencePromise`) | write when the parameter is by reference | G |
| `use ($x)` | three points (finding 8) | — | extractor: every outer origin; local answer: the form at body exit; `AssignedValueTyper`: whole-body type | **R-req: a requirement (corrected)**: PHPStan walks `use` in the outer scope | read at creation | G |
| `use (&$x)` | in, written back only while the enclosing activation is live (`capturedBack()`) | C-once: not once | `FileUses`: a copy; `TracedFormShapes::captured()`: by-ref = by-value | W-syn write, never certain | bind for the closure's lifetime | G |
| arrow function | literal: every outer non-parameter local; stored: the names it reads (`CallableComposition::captures()`, enters nested closures) | — | `TemplateEffects::escapes()` counts nested closures' parameters; `AssignedValueTyper`, `FileUses`: `fn() => $x = 1` is an **outer write** | body not collected | by-value capture of what it reads; never writes outside | G |
| `extract()`, `$$n`, `eval`, `compact`, `get_defined_vars`, `parse_str` | exposed (opened), **not rebound** | C-once, C-decl: own lists | seven lists (below); extractor: unknown | R: all; W-syn: all for `extract`, one-argument `parse_str`/`mb_parse_str`, `$$`, `eval`, `$GLOBALS[$k]`; not for `call_user_func('extract', …)`/`assert('…')` (R does) | per function | G |
| include | locals the `IncludeAnswer` names are exposed, not rebound; the target's writes not traced | C-once: not once | extractor: unknown; `ComponentTreeModel`: ignored | W-syn: the target's writes, closed over includes; W-certain: fixpoint | the target runs in the scope | G (graph and headers D) |
| `isset($a)`, `empty($a)`, `$a ?? x` | — (not a write) | — | `ExistenceCheckMarkingNodeVisitor`: the whole fetch chain guarded | R-names/values: read; R-req: guarded; First: read-first | guarded read | G |

The by-reference argument in phpstan-nette (disagreement D1 below):

| Mechanism | Rule |
|---|---|
| core `Composer::referencedArguments()`/`nativeHanded()` | write-back only into an entered body |
| `ComponentAddExtractor::writtenArguments()` | the analysing process's runtime reflection for internal functions; every plain variable for user calls |
| `ComponentTreeModel::defines()` | `FuncCall` only, PHPStan's `passedByReference()` |
| `StatementMentions`, `HandlerSenders` | call-site `Arg::byRef` only (invalid since PHP 5.4) |
| `AttachmentTraceHooks::opaqueCall()` | `OpaqueCall` reason `unbound` |
| `AssignedValueTyper::argumentParameter()` | by-ref out type; unresolved → unknown |
| `TemplateEffects::passedByReference()` | unresolved → not by reference |
| `ReadPoint` | blind |

Functions reaching the scope by name: core `ScopeAccess::FUNCTIONS`; `CallableComposition::isAssignedOnce()`;
`DeclaredClasses::writes()`; nette `StatementMentions::ALL_LOCALS` (adds `func_get_args`), `ComponentAddExtractor::
setElsewhere()` (adds `mb_parse_str`), `UntypedScope` (`parse_str` below two arguments), `ComponentTreeModel`,
`HandlerSenders::writes()`, `ImplicitBindingPruner::POISON_FUNCTIONS`; spaghetti `ReadVariablesVisitor::ScopeFunctions`
(adds `assert(string)`, `call_user_func` of a literal name), `WrittenVariablesVisitor::call()`. PHPStan models
`extract()` itself (`MutatingScope`'s after-extract state).

PHPStan has a shared definition of its own: `PHPStan\Node\VariableWritesNode` and `Node\Variable\VariableWrite`
(both `@api`, kinds assign, read-modify-write, inc/dec, array-dim write, list item, foreach, catch, closure use…), built
per statement result and emitted for function-like bodies only (six `VariableLivenessResolver::resolve()` calls), never
for a file's top level. It is the closest existing "one definition"; section 3 builds on its vocabulary.

#### Disagreements (a)

| # | Example | Mechanisms | Right |
|---|---|---|---|
| A1 | `$x = new A(); try { f(); } catch (B $x) {} $x->run();` | C-decl: A; C-val: A; extractor: A\|B | A\|B; `$x` is a `B` on the catch path |
| A2 | `$form->addText('x'); $f = function () { $form = new Form(); }; $form['x'];` | `ReadPoint::subtree()`, `ValuesOrigin`, `ContainerModel::isButtonParam()`, `HandlerSenders::createdBy()`, `RegistrationRecognizer::localAliases()`, C-env, C-once count the closure's write as the outer `$form`'s | the closure has its own scope; only `use (&$form)` writes reach out, when it runs |
| A3 | `$edit = $form['e']; $form->foo = 1; $edit;` | `ReadPoint::aliasOf()` loses the alias (a write of `$form`) | `$form` modified, not rebound |
| A4 | `$form->addText('a'); foreach ($others as $form) {} $form['a'];` | `ReadPoint::changedBetween()` sees no change: proves the add | `$form` may be another object: not proven |
| A5 | `function f(Form $form, $name) { $this->norm($name); $form->addText($name); }` with `norm(&$n)` | `ComponentTreeModel`: `'a'`; core: rewritten only when it enters `norm`; `StatementMentions`: blind | a resolved by-ref parameter rewrites (`@param-out` gives the type); unresolved: unknown |
| A6 | `$t = new Mailer(); $t = $this->getTemplate(); $t->title = 'x';` | `FileUses`: Mailer (first wins); `AssignedValueTyper`: Mailer\|Template | Template |
| A7 | `$s = new A(); $s->run(); $s = new B(); $s->run();` | `AssignedValueTyper` (the core's `receiverClass()` for Latte): A\|B, both calls opaque | `A::run()`, then `B::run()` |
| A8 | `$x = new A(); $x->go(); /** @var B $x */ $x = $this->make();` | `AssignedValueTyper::declaredOf()`: B at `go()` | A |
| A9 | `$name = 'a'; $this->addComponent(new C(), $name); $name = 'b';` | `ComponentTreeModel::literalsOf()`: {a, b} | `'a'` (PHPStan's scope agrees) |
| A10 | `$p = ['a' => 1]; $this->template->setParameters($p); $p['b'] = 2;` | `TemplateEffects::arrayVariable()`: {a, b}, b certain | {a}; arrays are values |
| A11 | `$name = 'a'; include 'x.php'; $form->addText($name);` | `ComponentTreeModel`, extractor: `'a'` | unknown unless the include's answer excludes `$name` (attachment asks `IncludeReach`: right) |
| A12 | `$file = 'a.latte'; extract($vars); setFile($file);` | core: `$file` keeps its ids | unknown (`EXTR_OVERWRITE`) |
| A13 | `function m(Form $f) { $f = new MyForm(); $f['a']; }` | `LocalVariableClassTracker`, `AttachmentTraceHooks::receiverClass()`: Form; `TracedFormShapes::reads()` never answers a parameter | MyForm (the core holds the allocation: right) |
| A14 | `$count = $count + 1;` in an included file | spaghetti First: write-first (the target is entered before the value) | read first: PHP evaluates the right side first |
| A15 | `a.php`: `$x = 1; include 'b.php';` with `b.php`: `echo $x;` | `IncludeReach::readsFirst('x')` is true (order-free union over targets) | false: `a.php` writes before `b.php` runs |
| A16 | `call_user_func('extract', $row); echo $a;` | spaghetti R: all; W-syn: finite | writes anything too |
| A17 | `mb_parse_str($q, $out)` | extractor: every local elsewhere | PHP 8 writes `$out` only |
| A18 | `[$rows[$i]] = [1];` | W-syn writes `$i` | `$i` read, `$rows` modified |
| A19 | `fn () => array_map(function ($t) { return $t; }, [])` | `TemplateEffects::escapes()`: `$t` captured | only outer locals the arrow function reads |
| A20 | `$f = $x; if ($x instanceof A) { $f->onClick[] = …; }` | `ContainerModel::resolveReceiverClasses()` types the assignment's value with the inner scope | the type at the assignment |

### 1b. Object identity and aliasing

| Decision | Mechanisms | Class |
|---|---|---|
| which names hold one object | core: may-alias sets of `ValueId`s per local and path (`PathState::$locals`, `Values`); allocations per `new` site × last three calls (`ValueId::allocation()`, `CONTEXT_DEPTH`), one object for every loop iteration; nette: printed text (`ReadPoint::holders()`/`aliasOf()`/`printed()`, `VisibleAdds::addsIn()`, `Nette\Forms\Rule\ControlExistence::chain()`), origin tokens (`ComponentAddExtractor::origins()`), local names (`TemplateEffects::init()`, `local:<frame>:<name>`), the only flow-sensitive must-alias (`AttachmentTraceState`/`AttachmentTraceHooks::exactOf()`), a flow-insensitive copy closure (`RegistrationRecognizer::localAliases()`) | G |
| what modifies a held object | core: nothing of its own; a domain's `leaf()`/`boundaryCall()` per method; field store union; nette: `ComponentTreeModel` (tree operations, D), `StatementMentions`/`AttachmentTraceHooks::escaping()` (own escape classification, own lists of reading/invoking builtins) | G event, D per method |
| clone | core: the original (`Values::of()`, `Composer::cloneWith()`); tree: an untracked copy id at the clone's offset (`ComponentTreeTraceHooks::cloned()`); attachment: the original (`exactOf(Clone_)` null); extractor: the original's origin | G |
| closure capture | finding 8, A19; `TemplateEffects::carriers()` carries only by-ref uses; `TracedFormShapes::captured()` ignores by-ref | G |
| store into and read back from fields | core: allocations and `holdsFields()` ids only, union; `$this` never; elements kept only for literal-key array locals (`ArrayLocals`); nette: `PropertyFormAccess::bindsProperty()` (own escape of `$this->p`), `TracedFormShapes::readsOnOther()` (`$self = $this; $self->p` is "another object") | G |
| handing to a call | core `handsOver()` decides entering; `opaqueCall()`/`escaped()` when unread; `Composer::nativeHanded()`/`internalHanded()` (by-ref and callables only for internal functions, every argument for an internal object); nette: `RegistrationRecognizer::handedOverAccesses()` keyed by method name + argument index universe-wide | G |
| returning | core: `ValueId::RETURNED` local, `returnedOutside()` escapes; nette: `HandlerSenders::createdBy()` (returns by position range), `TemplateEffects::returnedParameters()` counts closure returns, `TemplatePathResolver::returnedParts()` excludes them | G |

Disagreements (b):

| # | Example | Today | Right |
|---|---|---|---|
| B1 | `$b = clone $a; $b->x = $o; $a->x;` | core: `$a->x` gains `$o` | unchanged; `$b` is its own object with a shallow copy of `$a`'s fields |
| B2 | `$o->f = $a; $o->f = $b; $o->f` | {a, b} | b (strong update when `$o` is one object on every path) |
| B3 | `$a = &$b; $b = $y; $a` | old ∪ y | y |
| B4 | `$a = $this->createTemplate(); $a->setFile('a.latte'); $b = $a; $a = $this->createTemplate(); $b->render();` | `TemplateEffects::init()` keys by name: `$b` loses the file | two objects; `$b` renders `a.latte` |
| B5 | `$x = null; $this->onY[] = function () use (&$x) { $x->m(); }; $x = new A();` | core: the closure sees `null` (no later outer write reaches a deferred by-ref capture) | `A` |
| B6 | `$this->p = $grid; … $this->p->addColumn()` | the core keeps no field of `$this`: every domain decides | the trace's own object's fields per path (a method entered from outside starts from no path's state, which is why it is not done; a decision, 6.6) |

### 1c. Control flow

| Decision | Mechanisms | Class |
|---|---|---|
| statement order inside a body | core: the IR's evaluation order (`SummaryBuilder::calls()`), exposed only through `PathObserver::reached()` and `MethodSummary::getLeaves()` (source order with a syntactic "conditional" flag); nette by offsets: `ReadPoint::point()`/`spanning()`/`ranBefore()` (no loop back edges), `ReadPoint::changedBetween()`, `ValuesOrigin`, `SubmitterContext::submittedByFacts()`, `HandlerSenders::createdBy()`, `CallInjectsIndex::extract()`, `Nette\DicTracing\ContainerEventHandlers::appends()` (crosses factories), `AttachmentTracer::statementsOfCalls()` (re-derives the core's segmentation); spaghetti: IDX by offsets, `IncludeReach::readsFirst()` order-free, First pre-order | G |
| "conditional" | core: syntactic flag of `getLeaves()`, used as certainty by `Nette\Latte\Bridge\Tracing\TemplateClassCandidates::candidatesOfLeaves()`; `Nette\Forms\…\ContainerRegistrationDetector::branchInnerNodeIds()` (lexically inside if/switch/loop/try/ternary/match; `&&`, `??`, `?->`, an earlier `return` not); `StatementMentions::isConditional()`; `TemplateEffects::arrayVariable()` (not a top-level statement) | G |
| early exits | core: `Jump` (`return`, `throw`, `exit`, `break n`, `continue n`), `never` return types and `terminates()` after the body ran, nested `throw`/`exit` not (finding 7); nette: `ReadPoint::leaves()`, `SubmitterContext::leaves()` (last statement only, no `never`), `Nette\Forms\Analyzer\HandlerEnds` (own every-path analysis, knows `@return never` and `error()`); spaghetti: `certainRegion()` stops at the first top-level statement containing a `return`, ignores `throw`, `exit`, `goto` and every namespace but the first | G |
| try/catch/finally | core: `Composer::tryNode()` (thrown class from `throw new C`, unknown class enters and passes; `finally` on every way but `exit`); writes before a throwing call reach a `catch` only for a `ConvergingState` domain; nette: `CaughtReadNodeVisitor`/`CaughtReadMarker`, `ReadPoint::readBefore()`; spaghetti: `Rule\HeaderOutputCaughtCollector` + `HeaderOutputEndRule::isCaught()` (`ObjectType` over catch names, statement throws only, `finally` ignored) | G |
| loops | core: body re-run until locals stop growing (`Composer::loop()`/`carried()`), foreach over ≤ 8 literal or known items (`iteratedItems()`) unrolled, condition outside the loop (finding 6); spaghetti `SourceFacts::sites()` (in loop; any `goto` makes every site in-loop) | G |
| reachability of a write at a point | core: none as a query; spaghetti W-reach on PHPStan's scope (`Seed::Wrote` markers), falling back to positions when PHPStan widens them in a loop (`HeaderOutputEndRule::offendingWrites()`) | G |

Disagreements (c):

| # | Example | Today | Right |
|---|---|---|---|
| F1 | `$form->addText('x'); foreach ($rows as $r) { $form['x']->setValue($r); $form = new Form(); }` | `ReadPoint::ranBefore()`: the add certainly ran | from the second iteration `$form` has no `x` |
| F2 | `if ($skip) return; $this->addText($n);` | `ContainerRegistrationDetector`: unconditional (so is `$ok && $this->addText($n)`) | conditional |
| F3 | `try { … } catch (E $e) { $this->redirect('this'); }` | `ReadPoint::leaves()`, `SubmitterContext::leaves()`: the catch does not leave | it leaves (`never`) |
| F4 | `fn () => throw new E()` inside a handler | `HandlerEnds::endsSomewhere()` descends into it (the closure check does not stop `NodeFinder`): MAYBE | the handler's own ends only |
| F5 | `usort($x, function ($a, $b) { return $a <=> $b; }); return ['a' => 1];` | `TemplateEffects::returnedParameters()` opens the set | only the body's own returns |
| F6 | `$f = null; try { $f = new Form(); $this->load(); } catch (E $e) { $f->addText('a'); }` | the catch sees `null` unless the domain is converging | `$f` may be the form |
| F7 | `while ($row = $it->next()) { $form->addText($row); }` | the condition's call runs once, before the loop | before every iteration |
| F8 | `closed.php`: `if (!$ok) { throw new E(); } $i = 0;`, included in a `try` | spaghetti `certainRegion()`: `$i` certain | possible (the throw path writes nothing) |
| F9 | `/** @var-out int $x */ $x = 'a'; $ok && $x = 1;` | W-reach: writer line 3 on every path | {2, 3} |
| F10 | `foreach ($ids as $id) { if ($n++) { echo $label; } include 'label.php'; }` | IDX: the read is before the include | a later iteration reads what the include wrote |
| F11 | `if ($form->addText('a')->isFilled()) {}` | `BodyPositions` merges the call's span with the synthetic condition leaf's: the read gets before ∪ after | before |

### 1d. Dead branches and known conditions

Who asks PHPStan's scope (right): nette `Nette\Forms\Component\SubmitterContext` (`getScopeType`), `ExistenceGuard::guarded()`
(`hasExpressionType`), `ControlExistence`, `FormAccessExpressionTypeResolver::variableType()`,
`FormShapeUnknownAccessRule::guarded()`, the component rules (`ComponentExistenceRule`, `DirectFactoryCallRule`,
`GetComponentsArgumentsRule`, `UnattachedParentAccessRule`), `AttachmentTracer::traceAt()`, `TemplateUsageProvider`,
`PathVariableRule`; `ScopeValueTyper` runs a second `NodeScopeResolver::processStmtNodesInternal()` per body (the
domain's `Compose\ExpressionTypes` for template values). spaghetti: `IncludePathResolver::scopeStrings()` and the
ternary's `toBoolean()`, `Typing\IncludeRuns` (once flags), W-reach, `UnreachableAfterMarkerRule`,
`SeedEffects::specify()`, `OnceFlags::mayHaveRunUnresolved()`.

Who re-derives: the core never consults a scope (`Composer::branch()` asks `condition()` per arm; `?:`, `&&`, `||`, `??`
are always maybe; loop conditions are never asked). `NetteModel::condition()` (own `!`/`&&`/`||`/`true`/`false` algebra;
loose `==` and non-strict `in_array()` taken as identity: `$this->action == '1e1'` with `'10'` is false for the model,
true in PHP), `AttachmentTraceHooks::condition()` (`x === null` false for an exact object),
`ComponentTreeTraceHooks::condition()`/`returnsNull()` and `ComponentTreeModel::boundToNull()` (native return types,
literal bindings), `Nette\Forms\Tracing\LiteralTypes::of()` (a scope-free constant evaluator), `SubmitterContext::
submitterComparison()`, `ValuesOrigin::isValuesCall()`; none of `ReadPoint`, `ContainerRegistrationDetector`,
`HandlerEnds`, `VisibleAdds` considers a dead branch; `TemplateClassCandidates` takes an `if (false)` arm as MAYBE.
spaghetti's graph build folds without a scope (`IncludePathResolver::fold()`): both ternary branches and every
non-throw `match` arm, even for literal conditions (`include PHP_VERSION_ID >= 80000 ? 'a.php' : 'b.php'` has two
edges, PHPStan's walk one), and `ConstantTable` gives a constant every value any file `define()`s.

The split is: **dead or decided by PHP semantics and declared types** (constant conditions, `never`, native
nullability, loose comparison) is general and PHPStan decides it better; **decided by a domain's state** (the
presenter's action, a child's presence in the tree, an exact component) is domain knowledge, but the boolean algebra
around the atoms is general.

### 1e. Call resolution

| Decision | Mechanisms | Class |
|---|---|---|
| which callee runs | core `Dispatch\CallResolver` (`$this`/`static::`/`self::`/`parent::`, trait aliases), `DeclaredClasses::classOf()` (scope-free), `TraceHooks::receiverClass()` for other receivers; nette: `Nette\Component\Adds\ComponentAdds` (a whole interprocedural engine: `callees()`, `implementationsOf()` by a `token_get_all` scan, `resolve()`, `functionOf()` with a hand namespace fallback), `AssignedValueTyper` (it **is** the core's receiver typing for Latte traces, through `LatteTraceHooks::receiverClass()`), `TemplateRecognizer::typeOfExpr()` (a third typer), `AttachmentTraceHooks::receiverClass()`, `CrossClassEventHandlers::originClasses()`, `EventAppendIndex::typeNames()`, `CallInjectsIndex`, `LocalVariableClassTracker`, `HandlerEnds::classOf()`, `ReadPoint::addedByCallee()` (own private/final resolution, depth 3), `Nette\Forms\Analyzer\CalleeShapeResolver::methodNodeOf()` (reflection → re-parse → match by start line only), `RenderContextTracer::runsOnlyThroughItsCalls()` | G |
| by-reference parameters | 1a; spaghetti `ByReferencePromise` re-implements part of PHPStan's argument handling (acceptor selection, named and variadic arguments, out types, parameter-out extensions) | G |
| variadics, unpacking, named arguments | core: a variadic parameter or one after an unpacked argument binds nothing (`unbound` opaque call); `AssignedValueTyper`/`TemplateEffects::calledParameters()`/`TemplateRecognizer::argValue()` handle them each | G |
| callables as values | core `Ir\CallableCreation`, `ValueId::callable()`, `CallableComposition`; nette `ComponentAddExtractor::isCallableArray()`/`reference()`, `FormsTraceHooks::handlerName()` (a variable holding a callable is `'{closure}'`) | G |
| closure parameter binding | `ContainerModel::capturingClosureFor()`, `FormValuesParamTypeResolver::findClosureParam()` take the outermost closure with a parameter of that name (`function (Form $form) { $form->onRender[] = function (Form $form) {…}; }`: the outer one; PHP: the innermost) | G |
| event and handler dispatch | core `TraceHooks::eventHandlers()`, `Composer::fireEvent()`/`appendedHandlers()`; nette `SmartObjectEvents::appends()` (own `$this->onX[] =`, enters closures), `EventAppendIndex::appended()` (other receivers, not in closures, drops `foreach ($grids as $grid) { $grid->onReload[] = …; }`), `SignalWiring::collect()` (statement-level `Expression(Assign)` only), `EventContextLocator::index()` (misses `$h = function …; $form->onSuccess[] = $h;`), `ContainerModel::handlerMethodAssigns()`/`isRuleCallbackContext()`, `TracedFormShapes::registering()` (any two-item array whose second item is the name: `$opts = ['x', 'save']` registers `save`), `FormsTraceHooks::mayRegister()` (`strncmp('on')` vs `EventPropertyName::matches()`'s `on` + uppercase), `EventSenders`, `HandlerSenders`, `CrossClassEventHandlers`, `ContainerEventHandlers` | G mechanism ("a callable stored into an event property and run where the event fires"), D vocabulary (which properties are events, who fires them) |
| includes | core `Includes\IncludeResolver` contract (spaghetti's `Seam\IncludeResolver` answers it), `IncludeReach`; spaghetti's graph, `_once` flags (`Typing\IncludeRuns`, `OnceFlags`), path folding | G effects, D graph and headers |

### 1f. First-party, vendor and test code

Core: `ProjectPaths::firstParty()` (the configured `paths`, never command-line paths, excluded paths stay inside),
`VendorBoundary::isFirstParty()` (realpaths, memoised, raw path when realpath fails), `Support\TestCode`
(`autoload-dev`). nette duplicates: `Nette\Latte\Includes\FirstPartyPaths::contains()` (a copy of
`VendorBoundary::ofPaths()` on the same input, without the memo), `ComponentAdds::isFirstParty()` (false when realpath
fails), `MethodImplementations::scanned()` (own exclusion plus package roots, partly D). spaghetti uses none:
`Summary\FileUniverse` is `%paths%` ∪ `%analysedPaths%` through PHPStan's file finder, so excluded paths are outside it
and command-line paths inside; paths are normalised lexically (`IncludePathResolver::normalize()`); a test file's
include site contributes to the included file's entry. With `excludePaths: [lib/old]`, `include 'lib/old/x.php'` is
foreign for spaghetti and first-party for the core. One definition is a ruling question (6.9), not PHP semantics.

### 1g. Stores and memos keyed by such facts

- node identity (`spl_object_id`): `MethodSummaries` (summaries and `collected()`), `DeclaredClasses`,
  `CallableComposition::$assignedOnce`, `ComponentTreeTraceHooks::$stores`, `ComponentTreeModel` (identity-checked),
  `AttachmentTraceHooks` `$mentions`/`$leaves`/`$includeReaches` (not identity-checked), `ComponentAddExtractor`,
  `LatteTraceHooks` leaf memos (statement + frame + `PathState::localsKey()`), `TemplateEffects`;
- a statement list (attribute on its first node, checked by first/last/count): `Nette\Forms\Inference\SyntaxMemo`
  (`ReadPoint.closures`/`positions`/`subtree`, `VisibleAdds`, `EventContextLocator`);
- a file position: `AttachmentTraceHooks::$verdicts` by the call's start (chained `$x->getParent()->getParent()`
  shares one: a likely collision), `BodyPositions::$reached` (start:end, merges equal spans, F11), `TypedAddSites`,
  `ScopeValueTyper` (body start + classes, node types by relative span), `VisibleAdds::$adds`, clone and created ids;
- a line (two bodies on one line collide): `MethodSummaries::methodNodesByLine()`/`methodNode()` and its users
  (`SignalWiring`, `TemplateEffects`, `TemplatePathResolver`, `TemplateRecognizer`, `RenderFactsAssembler`,
  `RenderContextTracer`, `AssignedValueTyper::enclosingFrame()`), `CalleeShapeResolver::methodNode()`, `ComponentAdds`,
  `AttachmentTracer::method()`, frame keys `file:startLine`;
- a local name: Latte template identity `local:<frame>:<name>` (B4);
- a body: forms' local answers `"\0local\0class\0method"` (persisted, validated by read files);
- a content hash (right for syntax): nette `FileFactIndex`, `EventAppendIndex`, `ComponentAddIndex`, `CallInjectsIndex`,
  `ResolvedAppendStore`, `ChildAnswerStore`, `ScopeValueTyper`'s disk cache; spaghetti `SourceFacts` (content hash +
  `SummarySalt::parse()`), `WalkCache` (graph digest, file, context), `SummaryStore`; spaghetti does not use the core's
  `Support\TokenFactsStore` or `FileHashes`.

## 2. What the core has today

**IR** (`Summary\SummaryBuilder::build()`, syntax only, no scope): a `MethodSummary` per function-like body or script top
level (`MethodSummaries::scriptNode()`'s `{main}`): an ordered program of `Ir\Leaf` (a statement a domain reads; a
condition or loop header as a synthetic `Expression`), `CallSite` (calls in evaluation order, receiver and arguments
first; `new`; a pipe), `Branch` (if/elseif/else, switch with fall-through, match, and inside expressions `?:`, `??`,
`??=`, `&&`, `||`, nullsafe), `Loop` (assigned variables, the iterated element, an unrolled literal), `TryNode` (catch
types, finally), `Jump` (with the thrown class of `throw new C`), `MagicCall` (`__toString`, `count`, iterator,
`offset*`), `PropertyAccess` (hooks, `__get`/`__set`). Closures are listed apart (`getClosures()`), each its own
summary. A body using `goto` is unread (`jumps()`). `getLeaves()` flattens with a syntactic "conditional" flag. One
`MethodSummaries` per process (`orisai.trace.methodSummaries`) parses each file once through `Parse\SharedRichParser`
and summarises each node once; `release()` forgets all at once. `BodyCollector`s run once per body
(`collected()`): `SignalWiring`, `TemplateClassSites`.

**Path state** (`Compose\PathState`): path variables (`withVar()`, split paths: the lifecycle's action and view,
`\0thrown`), one `DomainState`, locals per activation (`Frame::activation()`: the body under its chain of calls) as
sets of `ValueId` strings, a heap of fields for allocations and `holdsFields()` ids (union only). `Flow` buckets the
ways out (`next`, `return`, `throw`, `exit`, `break:n`, `continue:n`, `abort:<kind>`) and joins paths with equal
variables (and partitions, `PartitionedState`, up to `Flow::MAX_PARTITIONS` 8); a join records a reason
(`conditionally in X::m()`).

**Values** (`Compose\ValueId`): `@this` (ENTRY), `@new:<class>@<site>/<context>` (allocation; `CONTEXT_DEPTH` 3),
`@fn:<file>:<pos>` (callables), `@unknown`, domain ids without `@` (`cmp:<parent>/<name>`, Latte's `own`). `Values::of()`
reads what an expression may be on a path; what it cannot read the domain's `value()` answers. Locals hold objects
only ("never asked for a value that cannot be an object", `TraceHooks::value()`); arrays only as literal-key items of
kept locals (`ArrayLocals`).

**Composition** (`Compose\Composer`): `invoke*()` entry points, `program()` per node, `callSite()` → resolution
(`CallResolver`), model (`BodyModels`, `models()`/`boundaryCall()`, `replaces()`), entering (`enter()`/`body()`), foreign
frames for other objects when `handsOver()`, opaque calls with reasons (`unresolved`, `unreadable`, `limit`, `unbound`,
`deferred`, `overridable`); `branch()` asks `condition()`; `loop()` re-runs to a fixpoint of locals (and of a
`ConvergingState`); `tryNode()`; `fireEvent()`; callable values run at invocation, as arms where handed or stored.

**Hooks** (`Compose\TraceHooks`, 25 methods): effects of a statement (`leaf()`), of a call not entered
(`boundaryCall()`, `undeclaredCall()`, `callsBack()`), of a `new` (`allocation()`), what an unread expression is
(`value()`, `iterated()`, `receiverClass()`, `magicAccessor()`), whether to enter (`handsOver()`, `models()`,
`skipsCall()`, `replaces()`, `mayOverride()`), termination (`terminates()`, `mayTerminate()`), conditions
(`condition()`), loss of sight (`opaqueCall()`, `escaped()`, `exposed()`), events (`eventHandlers()`), fields
(`holdsFields()`), the path before a call (`beforeCall()`), unreachable statements of a running body
(`unreachable()`). A hook may change the path's domain state and variables, never its locals (the core assigns them
after `leaf()`, `Values::assigned()`). Observers: one `PathObserver` (`reached()`, `left()`), one `TraceRecorder`.

**What a domain is not asked**: what a statement writes or reads, which names alias, whether a branch is dead,
whether a point is before another. It answers those by its own walks (below) or by re-reading `PathState` through
`Values::of()`.

**Budgets**: `MAX_DEPTH` 64, `MAX_VENDOR_DEPTH` 8, `MAX_VENDOR_ENTRIES` 512, `MAX_BODY_ENTRIES` 4,096 per trace;
`BudgetListener` told once; a spent trace answers open.

**Order independence**: `Support\OpenQuestions` (cycles cut whichever asked first; provisional answers kept within a
generation; guards; taint), `Support\QuestionMemo` (keeps a value for the process only when nothing beneath was cut).
`computing(kind)` tallies the values computed.

**Where the domains bypass it** (their own walks over syntax; section 4 counts them):

- phpstan-nette forms: `ReadPoint` + `SyntaxMemo` (presence before a read on a receiver the trace did not create:
  writes, changes, aliases, holders by offsets), `VisibleAdds` (printed receiver + name over the body),
  `EventContextLocator`, `ValuesOrigin`, `SubmitterContext`, `HandlerEnds`, `ContainerModel`'s per-call walks,
  `TracedFormShapes::reads()`/`callGraph()`/`registering()`/`absentNamed()`, `FormsTraceHooks::heldInProperties()`
  (per reached leaf and path, unmemoised), the per-file `FileFactIndex` → `RegistrationRecognizer` (about fifteen walks
  per method on a cold cache) and `Nette\Forms\Graph\ClosureScope`;
- component: `ComponentAddExtractor` (twice per file: sites and index), `UntypedScope`, `FunctionReturns`,
  `EventAppendIndex`, `EventSenders`, `HandlerSenders`, `CallInjectsIndex`, `ChildAnswerStore::absentNamed()`, inside
  the trace `ComponentTreeTraceHooks::stores()`, `ComponentTreeModel::definitions()`/`writes()`, `StatementMentions`,
  `AttachmentTracer`;
- Latte: `AssignedValueTyper` (as the core's receiver typing), `ScopeValueTyper` (a PHPStan pass per body),
  `TemplateEffects` (per statement and locals state), `TemplatePathResolver`, `RenderFactsAssembler`,
  `Latte\Bridge\TemplateProperties\FileUses` (two passes per body of every candidate file);
- phpstan-spaghetti uses no part of the walk: only `Support\BootstrapFilesLoader`, `Support\PhpstanRuntimeStubs` and the
  include contract (`Seam\`, enforced by its `SeamTest`). Its walk is PHPStan's own inference
  (`NodeScopeResolver::processFileNodes()` per context, `Spaghetti\Summary\SummaryBuilder::walk()`), with markers in
  PHPStan's flow; its per-file facts are twelve syntax passes per changed file (`SourceFacts::extract()`: the rich
  parse with `SeedVisitor`, `ReadVariablesVisitor`, `WrittenVariablesVisitor`, names, constants, sites, the end
  marker, the certain region, `reachesThis()`, `hasCode()`), plus `IncludeDefinedVariableRule::indexOf()` (an
  uncached rich parse and a full traversal per file with a resolvable include) and `IncludePathResolver::fold()` about
  seven times per include node during the analysis. **It should not use the composer for typing** (its answers are
  PHPStan's types and certainty, which only PHPStan's walk gives), but it should take the general definitions — the
  variable effects, guardedness, stopping points, try/catch coverage, reaching writes — from the core, fed by the walk
  it already runs (section 3, `ScopeSink`), instead of its seven own definitions.

## 3. Proposal: the facts the core owns

### 3.1 The rule

The core computes, once per body node and process, every general fact about the body; a domain reads them and
contributes only models of code the core cannot analyse. **A domain never walks syntax**: no `NodeFinder`,
`NodeTraverser`, `getSubNodeNames()` or offset comparison over a body outside the core. A domain may still recognise
its API at a point the core hands it (a call site with its resolved method, a property store, a statement) — that is
reading a node, not walking a body.

### 3.2 What PHPStan already knows and the core uses instead of duplicating

| Fact | PHPStan's notion | Used how |
|---|---|---|
| types at a point | `Scope::getType()`/`getNativeType()` | the scope tier; domains' `ExpressionTypes` today |
| narrowing, dead arms | the scope at an arm's first statement; `getType($cond)` constant true/false; `UnreachableStatementNode` | `Arm::getRuns()` NEVER/CERTAIN |
| never-returning code | a `never` expression ends the statement; always-terminating statements | `StoppingPoint::NEVER_CALL` |
| definedness | `Scope::hasVariableType()` (yes / maybe / no) | `ReachingWrites::getDefined()` in the scope tier |
| guarded reads | `Scope::isInExpressionAssign()`, `isUndefinedExpressionAllowed()` | `VariableEffect::GUARDED_READ` in the scope tier (spaghetti's R-req) |
| by-reference writes | virtual `VariableAssignNode`s for written-back arguments, `@param-out`, parameter-out extensions | `MAY_WRITE` → `WRITE` with the out type |
| receivers returned | `@return $this`/`static`/`self`, `@phpstan-self-out` | `CallEffect::$returnsReceiver` by default |
| callables run now or later | `isImmediatelyInvokedCallable()`, `getClosureThisType()` | `CallEffect::$runsCallables`/`$keepsCallables` by default |
| side effects | `hasSideEffects()`, `@phpstan-pure`/`@phpstan-impure` | "modifies nothing" for unread methods (6.1) |
| variable writes of a function-like | `VariableWritesNode`/`VariableWrite` (`@api`) | the vocabulary of `VariableEffect`; not the top level, so not enough alone |

What PHPStan has no public notion of, so the core computes it: **object identity** (PHPStan types values; two
variables of one type are not known to be one object); **modification of an object through a call** (only by-reference
parameters and self-out types); **cross-body effects** (what a callee body does to its arguments); **points and order
within a statement** (PHPStan visits in order but exposes no ids or "between"); **reaching writes** (PHPStan tracks
types, not the write that gave them — spaghetti encodes write positions into a pseudo-variable's type to get them);
include semantics in a scope (spaghetti's).

### 3.3 Two tiers of computation, one answer

- **Syntax tier**, always: computed from the summary pass of the body (the IR already holds the evaluation order and
  the statements; effects are read off the same nodes in the same pass, so no new walk). Deterministic per node.
- **Scope tier**, for first-party bodies: dead arms, never-calls, guardedness, by-reference out types, definedness.
  Fed by a PHPStan walk a consumer already runs (`ScopeSink`: spaghetti's per-context walk, PHPStan's analysis of the
  file, `ScopeValueTyper`'s pass), never by "whichever walk happened first": a body's facts are computed with the scope
  tier exactly when the body is first-party and a scope pass for it exists by rule (decision 6.4), and `isScoped()`
  is part of every key a consumer stores.

### 3.4 Tiers, reasons, openness

Every fact carries `Tier::CERTAIN` (holds on every run reaching the point; a certain finding may rest on it),
`POSSIBLE` (some run, or not excluded) or `NEVER` (no run the core can see), and a `Reason` for anything not certain
(`conditional`, `scope`, `include`, `byRef`, `unread`, `captured`, `goto`, `budget`, `domain:<…>`). The existing tiers map
onto it: the tree's `Certainty` (present/maybe/never), forms' presence, spaghetti's certain/possible tier, PHPStan's
`TrinaryLogic`. An open value (a domain's `UNRESOLVED_ORIGIN`, the tree's open container) is a fact with `POSSIBLE` and
its reasons; a fact never claims `CERTAIN` past an `unread`, `scope`, `include` or `budget` reason.

### 3.5 The API (sketch, not implemented; parses on PHP 7.4)

The value objects are final classes with a constructor and getters; shown here by their fields. The complete sketch
was linted with `php7.4 -l`.

```php
namespace OriPhpstan\Trace\Facts;

final class Tier { public const CERTAIN = 2; public const POSSIBLE = 1; public const NEVER = 0;
	public static function join(int $a, int $b): int; }

final class Reason { /* CONDITIONAL, SCOPE_ACCESS, INCLUDE, BY_REFERENCE, UNREAD_CALL, CAPTURED_BY_REFERENCE, GOTO,
	BUDGET, DOMAIN prefix */ public function __construct(string $kind, string $where); }

// A statement or call of a body in evaluation order; dense ids per body, never compared across bodies.
final class Point { public function __construct(int $id, int $line, int $position); }

final class VariableEffect
{
	public const READ = 'read';            // $a, "$a", $a->m(), f($a) by value, $a['k']
	public const GUARDED_READ = 'guarded'; // isset($a), empty($a), $a ?? x, the read of $a ??= x
	public const WRITE = 'write';          // =, list(), foreach, catch, the write of ??=
	public const UPDATE = 'update';        // .=, +=, ++, --
	public const UNSET = 'unset';
	public const BIND = 'bind';            // =&, foreach by reference, global, static
	public const WRITE_THROUGH = 'through';// $a['k'] = x, $a->p = x: same value, modified
	public const MAY_WRITE = 'mayWrite';   // by-ref argument, extract(), include, a use(&$a) closure run here
	public const EXPOSED = 'exposed';      // compact(), get_defined_vars(), include may read it
	public function __construct(string $kind, ?string $name /* null: every variable */, Point $point, int $tier,
		?Reason $reason, ?\PhpParser\Node\Expr $value);
}

final class ReachingWrites { /** @param list<VariableEffect> $writes @param list<Reason> $reasons */
	public function __construct(array $writes, int $defined /* Tier */, array $reasons); }

final class StoppingPoint { /* RETURN, THROW, EXIT, NEVER_CALL, END */
	public function __construct(string $kind, Point $point, int $tier, ?\PHPStan\Type\Type $thrown,
		int $caught /* Tier of an enclosing catch of the body taking it */); }

final class Arm { /** @param list<int> $points */
	public function __construct(?\PhpParser\Node\Expr $condition, int $runs /* NEVER: dead by PHPStan */,
		?Reason $decidedBy, array $points); }

final class Place { /** @param list<string> $path */ public function __construct(string $root, array $path = []); }

// An object the body names: created here (NEW, CLONE — a new object, fields copied shallow — CREATED_BY_CALL) or
// arriving (PARAMETER, THIS, RESULT). The composer instantiates it per activation as a ValueId.
final class LocalObject { public function __construct(int $id, string $origin, Point $point, ?int $clonedFrom = null); }

final class ObjectEvent { /* MODIFIED, MAY_MODIFY (unmodelled call), HANDED, ESCAPED, RETURNED, CAPTURED */
	public function __construct(string $kind, int $object, Point $point, int $tier,
		?\PhpParser\Node\Expr\CallLike $call); }

interface BodyFacts
{
	/** @return ClassMethod|Function_|Closure|ArrowFunction */
	public function getNode();
	public function isScoped(): bool;
	/** @return list<Point> */
	public function points(): array;
	public function pointOf(\PhpParser\Node $node): ?Point;
	/** @return list<VariableEffect> in evaluation order */
	public function effectsAt(Point $point): array;
	/** @return list<VariableEffect> */
	public function effectsOn(string $name): array;
	public function reachingWrites(string $name, Point $point): ReachingWrites;
	public function reaches(Point $from, Point $to): int;               // Tier: every path / some / none
	public function changedBetween(string $name, Point $from, Point $to): int;
	public function runs(Point $point): int;                            // NEVER after a stopping point, in a dead arm
	/** @return list<Arm> outermost first */
	public function armsAround(Point $point): array;
	/** @return list<StoppingPoint> */
	public function stoppingPoints(): array;
	/** @return list<LocalObject> */
	public function objects(): array;
	/** @return array<int, int> object id => Tier */
	public function heldAt(Place $place, Point $point): array;
	/** @return list<list<Place>> must-alias groups */
	public function aliasesAt(Point $point): array;
	/** @return list<ObjectEvent> */
	public function eventsOf(int $object): array;
	/** @param Closure|ArrowFunction $closure @return array<string, bool> name => by reference */
	public function captures($closure): array;
	/** @return list<Reason> why the facts are partial (goto, budget) */
	public function openness(): array;
}

interface BodyFactsProvider
{
	/** @param ClassMethod|Function_|Closure|ArrowFunction $node */
	public function of($node, string $file): BodyFacts;
	public function scopeSink(string $file): ScopeSink;   // fed by a PHPStan walk the consumer already runs
}

interface ScopeSink { public function node(\PhpParser\Node $node, \PHPStan\Analyser\Scope $scope): void;
	public function finish(): void; }

// What a domain contributes for a call the core does not read: never a walk.
final class CallEffect
{
	/** @var list<int> */ public array $modifiesArguments = [];  // positions, -1 the receiver
	public bool $modifiesNothing = false;
	public bool $returnsReceiver = false;
	public ?int $returnsArgument = null;
	public ?\PHPStan\Reflection\ClassReflection $creates = null; // with $childName: a child of the receiver
	public ?\PhpParser\Node\Expr $childName = null;
	/** @var list<int> */ public array $runsCallables = [];
	/** @var list<int> */ public array $keepsCallables = [];
	public bool $terminates = false;
}

interface CallEffects
{
	public function effectOf(\PHPStan\Reflection\ExtendedMethodReflection $method,
		\PhpParser\Node\Expr\CallLike $call, \PHPStan\Reflection\ClassReflection $receiver): ?CallEffect;
	public function fingerprint(): string; // part of every store key
}
```

What the composer then does with them: `Values::assigned()` applies `effectsAt()` (one definition, the catch variable
and assignments in any expression included); a `Branch` arm whose `getRuns()` is NEVER is skipped before
`condition()` is asked; `condition()` is asked only for domain atoms, the core combining `!`/`&&`/`||` and PHP's
comparisons; a clone is a new allocation with the fields copied; a field store into an object held by a single-object
must-alias place on every path replaces (strong update); `CallEffect` replaces the per-domain modelling in
`boundaryCall()` of the generic part (receiver returned, creation, callables), `boundaryCall()` keeping the domain
part (what an add does to the tree).

What a domain contributes afterwards, examples: "this call adds child X of class Y to its receiver and returns it"
(`ComponentTree`/`FormFactories`), "this include runs file F and may write these variables" (`IncludeResolver`), "this
method returns its receiver" (only where PHPStan's declaration does not say so), "this event fires handlers with these
arguments" (`SmartObjectEvents`, `EventHandlerSource`), "a `TextResponse` renders the template it keeps", "this
builder method adds a clause". What it no longer does: decide a write, an alias, an order, a dead branch, a capture.

### 3.6 Budgets, cycles and order

- `BodyFacts` of one body is linear in the body's size and depends on the body node, its file, the scope tier and the
  `CallEffects` fingerprints only: no budget, no open question, order-independent by construction.
- Facts that cross bodies (a first-party helper modifies its argument; a callee's returned object) are what the
  composer computes today, and stay under its budgets and under `OpenQuestions`: a cut question or a spent budget
  makes the consuming fact `POSSIBLE` with reason `budget`/`cycle`, never `CERTAIN`. Per-body effect summaries
  (profile 2026-11-27 proposal 1, "additive effect summaries built by the trace") are a later layer on top, keyed like
  the answers (6.8).
- A memo of facts is keyed by node identity like `MethodSummaries` and released with it (the release rule there:
  freed nodes' ids are reused).

### 3.7 Store keys

A persisted answer that consumed facts already records its read files with hashes; it adds the facts' format version
(a `FACTS_VERSION` constant salted like `FormShapeCache`'s code version), every contributing `CallEffects::fingerprint()`
(as `BodyModelRegistry::digest()` and `IncludeResolvers::digest()` are today) and `isScoped()` of each body it read.
Per-file facts (spaghetti's, the nette indexes) stay keyed by content hash plus the facts version. Nothing is keyed by
a domain's question below the answer (tracing.md, Direction).

## 4. The shared walk revisited, counted

### Method

phpstan-nette `88e67ce7` and this core extracted with `git archive` into a scratch directory, `vendor` copied with the
installed core replaced by this repository's `src`; the profiling generator (`phpstan-nette/tools/profiling/
generate.php`) at `30 50 15 30 300` (565 analysed files: 300 model classes, 7,500 methods, 206,850 nodes; 265 other files,
48,719 nodes, 980 function-likes and 38 scripts; **255,569 analysed nodes**); one process, `--debug`,
`orisai.trace.buildWorkers: 1`, `run.sh`'s settings, load below 1. Instrumentation (`tools/semantics/`, kept):
`instrument.php` counts every node a library `NodeFinder`/`NodeTraverser` visits by its caller, every node of the
hand-written recursive walkers (`getSubNodeNames()`), `BodyNodes::find()` by its caller, every `Composer::body()` walk
with the hooks' class, the paths entering and the body's AST size, the summary builds, `MethodSummaries::collected()`,
`OpenQuestions::computing()`, `SyntaxMemo`'s computations; `report.php`, `groups.php` and `merge-bound.php` read the
dumps, `count-nodes.php` counts the analysed nodes. A "pass" is node visits ÷ 255,569 (vendor files the trace reads
are in the numerator, so it is a ratio, not literally whole passes). Findings were identical in every run (139 lines).

### Core body walks (first run)

| domain (hooks) | body walks | paths entering | distinct bodies | first-party walks | AST nodes walked |
|---|---:|---:|---:|---:|---:|
| Latte | 2,528 | 2,548 | 802 | 2,528 | 76,316 |
| component tree | 1,174 | 1,518 | 169 | 551 | 43,936 |
| forms | 8,908 | 11,788 | 268 | 3,115 | 352,502 |
| attachment | 10 | 10 | 10 | 10 | 303 |
| **all** | **12,620** | **15,864** | **860** | | 473,057 (1.85 passes) |

- 860 distinct bodies, 1,249 body–domain pairs: 537 bodies walked by one domain, 257 by two, 66 by three.
- Walks per body: mean 14.7, median 3, p90 15, maximum 1,064. Per domain: forms 33 walks per body, tree 7, Latte 3.2.
- **A merged walk** that walks each body as often as its busiest domain does — a lower bound of any shared walk —
  gives 11,106 walks (−12.0 %), 14,006 paths (−11.7 %).
- Context: the 2026-11-29 count (tracing.md, "Per-process reuse of traces") was 34,088 path entries with tree 8,427,
  forms 21,134, Latte 2,548. With the body models off (`traceModelledBodies: true`) this application gives 28,428
  (forms 23,231, tree 2,639, Latte 2,548, findings identical): the Kdyby and nette/forms models halve forms and the
  tree; Latte is unchanged to the entry. The rest of the difference is changes since that count, not attributed.
- `OpenQuestions::computing()`: forms answer 110, forms body 23, tree answer 72, render facts 611, scope pass 108, memo
  seeds 170, memo trace 51, memo row 11, resolved append 46, php parse 1,689. Summaries built: 1,085.

### Library syntax walks (first run)

| group | node visits | passes | mechanisms |
|---|---:|---:|---:|
| domain per-file indexes | 2,613,409 | 10.23 | 27 |
| domain per-body / per-read walks | 1,349,186 | 5.28 | 47 |
| core summary and per-leaf re-walks | 1,259,688 | 4.93 | 9 |
| core syntax re-derived per question inside the walk | 1,029,875 | 4.03 | 5 |
| PHPStan inference re-run by `ScopeValueTyper` | 3,621 | 0.01 | 1 |
| **total** | **6,255,779** | **24.48** | 89 |

The largest, by caller:

| node visits | mechanism | group |
|---:|---|---|
| 541,218 | `Summary\MethodSummaries::methodNodesByLine()` | core index |
| 513,643 | `Dispatch\DeclaredClasses::capturesByReference()` | core per question |
| 492,596 | `Dispatch\DeclaredClasses::assignedOnce()` | core per question |
| 410,368 | `Nette\Forms\Graph\ClosureScope::innerNodeIds()` | domain per body |
| 363,268 | `Nette\Forms\Index\RegistrationRecognizer::componentMutations()` | domain per file |
| 436,799 | `Nette\Component\Adds\ComponentAddExtractor::visit()` + `pushChildren()` | domain per file |
| 267,026 | `Ir\CallableCreation::collect()` (per leaf) | core per leaf |
| 511,318 | `Nette\Forms\Index\FileFactIndex::extractFacts()` + `fileClassLikes()` (one pass each) | domain per file |
| 194,825 | `Nette\Latte\Bridge\RenderFactsAssembler::callsAndInstantiations()` | domain per file |
| 733,482 | `RegistrationRecognizer::returnedVariableNamesForStmts()`, `passThroughEdges()`, `localAliases()`, `handedOverAccesses()` | domain per file |
| 180,962 | `Summary\ScopeAccess::of()` (per statement) | core per leaf |
| 174,829 | `Nette\Forms\Tracing\FormsTraceHooks::heldInProperties()` (per leaf and path) | domain in the walk |
| 152,152 | `Nette\Component\Tracing\ModelledMembers::replaced()` | domain per file |
| 141,553 | `Nette\NetteTracing\ComponentTree\ComponentTreeTraceHooks::stores()` | domain in the walk |
| 137,413 | `Nette\Latte\Bridge\Tracing\ScopeValueTyper::locate()` + `context()` | domain per body |
| 85,376 + 82,568 | `SummaryBuilder::build()` (its call finder) + `yields()` (per leaf and condition) | core |

The forms rule side is small here: `SyntaxMemo::of()` 1,126 calls, 200 computations, `ReadPoint::addedBefore()` 107,
`aliasOf()` 21 (894 + 474 node visits).

**Cold run with the stores kept** (the same process setup, second run): 0.53 passes (136,342 node visits), core walks
10 (attachment only): the stores do their job; everything above is a first-run (and after-an-edit) cost.

### What the facts would save

- **Certain** (the facts replace them by lookups): the core's per-question syntax (4.03 passes) and per-leaf re-walks
  (`CallableCreation::collect()` 1.04, `ScopeAccess::of()` 0.71, `yields()` 0.32, `Leaf::collect()` 0.14,
  `ArrayLocals::walk()` 0.09: 2.30 passes): 6.3 passes, against about 0.5 passes the facts add to the one summary
  build (the build already visits every node; recording effects there is the same walk).
- **Likely** (domain walks that decide general semantics, section 1): the per-body and in-walk walks of 1a–1c
  (`ClosureScope`, `heldInProperties()`, `stores()`, `ComponentTreeModel`, `AssignedValueTyper`, `ScopeValueTyper::
  locate()`/`context()`, `ValuesOrigin`, `ReadPoint`, `VisibleAdds`, `EventContextLocator`, `TemplatePathResolver`,
  `SubmitterContext`, `HandlerEnds`, …): 3.5–5.3 passes depending on how much of each is domain recognition that
  stays as a point callback.
- **Possible** (one shared per-file pass for the indexes, each index registering the node kinds it recognises, and
  reading the facts for aliases and origins): 10.2 passes → about 1 + the indexes' callbacks, 8–9 passes saved.
- Range: **6 to 21 of 24.5 passes**, i.e. 25 % to 85 % of the library's syntax node visits of a first run; none on a
  cold or warm run (0.5 and 0 passes today).
- **The trace walks themselves**: a merged walk saves at most 12 % (above). Facts make each walk cheaper (no hook
  re-derives syntax per leaf and path: `heldInProperties()`, `stores()`, `DeclaredClasses`), not fewer. Fewer walks need
  the deferred reuse designs (21 % repeated roots measured on 2026-11-29; the post-constructor prefix ≈7 %).
- **Assumptions**: node visits as the unit (a `NodeFinder` visit and a callback are comparable, an IR step is counted
  by the body's AST size); one application shape (forms- and factory-heavy, profile 2026-11-27 "plausibility"); the
  per-file index share depends on how many files hold no domain code (here 300 of 565 are model classes every index
  still walks).
- **Risks**: answers change where today's definitions are wrong (section 1's examples); byte-identical migration
  needs each old definition reproduced as a named selection over the facts first (section 5); a scope tier adds a
  PHPStan pass for bodies no consumer scopes today (decision 6.4); facts held per node raise the peak memory with the
  summaries (released together).

## 5. Migration order

Every step lands alone with byte-identical findings, answers and persisted stores unless marked **answer change**,
proven by a differential run: the old and the new mechanism computed side by side over the fixture corpora (forms
`DumpType` and inference, Latte `App`/`Fleet`, `LatteForms`, component fixtures; spaghetti's `Typing\*InferenceTest`
fixtures and `Integration\FactsCacheTest`'s generated tree and reference digests) and over the generator application,
asserting zero differences, as the perf round did for `SyntaxMemo` (0 differences over ~64,000 reads); then the old
one is deleted. Counts are pinned by unit tests on counters (`tools/semantics/` for the walk counts), never time.

1. **Done 2026-11-30** ([below](#step-1-landed-2026-11-30)). **`VariableEffect` per point, syntax tier, internal**
   (`Facts\VariableEffects` from the summary build). First
   consumers inside the core: `SummaryBuilder::writesAny()`, `CallableComposition::isAssignedOnce()`,
   `DeclaredClasses::assignedOnce()`/`writes()`, each rewritten as a named selection over the effects that reproduces
   its current answer (including its current mistakes, listed in the test). Deletes three body walks (4.0 passes
   measured). Proof: the three old functions run beside the new over every body the corpora summarise.
2. **Spaghetti's write and read sets** consume the effects of the top level: `WrittenVariablesVisitor` (W-syn),
   `ReadVariablesVisitor` (R-names, R-values), `readFirst()`, `SeedVisitor::assignedNames()`; still selections that
   reproduce today's sets. Requires the core summary of a script's top level as spaghetti parses it (its own rich parse
   with `SeedVisitor`; the effects must ignore marker statements). Proof: `FactsCacheTest`'s digests and the reference
   application's summaries byte-identical. Deletes two visitors and a NodeFinder.
3. **Core side done 2026-11-30** ([below](#step-2s-requests-and-step-3-landed-2026-11-30)). **Reaching writes and
   `changedBetween()`/`reaches()`** (syntax tier, flow over the IR). Consumers: nette's
   `ReadPoint::writesOf()`/`changedBetween()`/`aliasOf()`/`holders()`/`ranBefore()` (then `SyntaxMemo` goes), spaghetti's
   IDX (`IncludeDefinedVariableRule::indexOf()`/`readsAfter()`), `ValuesOrigin::lastAssignBefore()`. Byte-identical
   only with selections reproducing the offset semantics; the corrected semantics (A2–A4, F1, F10) is the **answer
   change** of step 3b, after the owner's ruling per finding class.
4. **Core side done 2026-11-30** ([below](#step-4-the-core-side-the-scope-tier-2026-11-30)): the scope tier
   (`ScopeFacts`, fed by `ScopeFeed`), never-returning calls as stopping points; consumers not moved yet.
   **Stopping points and try/catch coverage**, then the **scope tier** (`ScopeSink`): spaghetti's `HeaderOutputEndCollector`
   stops, `HeaderOutputCaughtCollector`/`isCaught()`, `certainRegion()`, R-req's guards; nette's `HandlerEnds`,
   `ReadPoint::leaves()`, `SubmitterContext::leaves()`. Spaghetti feeds the sink from its own walk (its walk is the scope
   tier for scripts); its W-reach markers stay until reaching writes in the scope tier reproduce them.
5. **Core side done 2026-11-30** ([below](#step-5-the-core-side-phpstan-decides-what-the-syntax-cannot-2026-11-30)):
   dead arms and loops that run in the scoped flow; the composer and the consumers not moved yet.
   **Dead arms from PHPStan in the composer** (`Arm::getRuns()` before `condition()`), loop conditions evaluated per
   iteration, nested `throw`/`exit` as jumps, assignments in any expression (`Leaf::getAssignments()` beyond
   expression statements), the catch variable bound: **answer change** (more precise only, never less: a NEVER arm
   removes paths), needs a ruling ("at least as precise", as for tree answers projected from forms).
6. **Core side done 2026-11-30** ([below](#step-6-the-core-side-object-identity-2026-11-30)): `objects()` with
   `CallEffect`(s), the structure of statements, the scope pass; consumers not moved yet.
   **Identity in the facts**: `LocalObject`, `aliasesAt()`, `eventsOf()`, `CallEffects`. Consumers: `AttachmentTraceState`'s
   must-alias (`exactOf()`), `ReadPoint::holders()`/`aliasOf()`, `VisibleAdds`' printed keys, `ComponentAddExtractor::
   computeVariableOrigins()`, `TemplateEffects::init()`'s name-keyed identities (B4), `RegistrationRecognizer::
   localAliases()`. Receiver typing from held allocations in `CallResolver` (then `DeclaredClasses`, then the scope),
   replacing `AssignedValueTyper` as `receiverClass()`.
7. **Composer side done 2026-11-30** (the two unsound behaviours, step 6's section); the consumers' clone models remain.
   **Clone as its own object** (deferred item; core change in `Values::of()` and `Composer::cloneWith()`): a new
   allocation at the clone site with the original's fields copied; drops `ComponentTreeTraceHooks::cloned()`. **Answer
   change** (B1) — ruled by the owner already.
8. **Strong updates and `$this`'s fields** (B2, B3, B6): **answer change**, decision 6.6. **Done 2026-12-12** ([its section](#step-8-strong-updates-and-thiss-fields-2026-12-12)).
9. **Locals carrying shapes for properties and handler parameters** (the owner's "local answers carry the shape …
   referenced objects that are mutable and not cloned"): needs steps 6–8 (a property path is a `Place`, a handler
   parameter is bound to the fired object's id, `ObjectEvent::MODIFIED` carries the later modifications).
10. **Keyed domain states and per-domain hooks** (trace-extraction.md section 3, contracts only; a single-domain walk
    unchanged).
11. **Per-process reuse and the two reuse designs** (provisional answers across generations; the composer forked after
    a constructor), together, as the owner said; with facts the memo key is smaller (no domain re-derivation in the
    state).
12. **The merged walk**, last (expected ≤ 12 % of walks, section 4).
13. **The query-builder domain** (phpstan-nette `docs/internals/query-tracing-study.md`) as the first new consumer.
    From the facts, beyond what forms need: entry points at every body creating a builder (`objects()` with
    `CREATED_BY_CALL` from a `CallEffects` of `select()`/`command()`), a caller index for returned builders (call sites
    and `RETURNED` events), `CallEffect` models for every builder method (modifies the receiver, returns it), "a
    reused variable starts a new query" (a `WRITE` rebinds — the general rule, already the core's), the clause's
    presence per path (tiers), and string values for SQL text (decision 6.2). It needs no syntax walk of its own.

### Step 1 landed (2026-11-30)

**What landed.** `Facts\VariableEffects::of($body)` (public, for steps 2–3; `public-api.md`): the effects of one
function-like body or script top level on its locals, from one syntax pass of its own (`Facts\VariableEffectsBuilder`,
internal), kept as an attribute of the body node (released with the AST; `VariableEffects::computed()` is the test
counter). `Facts\VariableEffect`: kind, name (null: every variable, or a variable variable with its `Variable` node),
`Point`, `Tier`, `Reason`, the assigned value, and whether the effect is part of computing a written place. The three
checks are `Facts\Selection::assignedOnceAsCallableComposition()`, `assignedOnceAsDeclaredClasses()` and
`writesAnyAsForeachUnrolling()` (internal); the old walks are deleted from `src/` and kept in
`tests/Unit/Facts/LegacyWriteChecks.php` for `SelectionDifferentialTest` until step 3b.

**Effects per construct** (`VariableEffectsTest`, one fixture method per row of section 1a's table; PHP 8 and 8.5
syntax in `Constructs80`/`Constructs85`, skipped below PHP 8.0):

| Construct | Effects (kind, tier, reason) |
|---|---|
| parameter `$a`, `&$b`, `...$c` | entry: write / bind, certain, `parameter` (detail `&`, `...`) |
| closure `use ($x)` / `use (&$x)` | creating body: exposed, certain, `closureUse:byValue`/`byReference`; the closure's entry: write / bind |
| arrow function | creating body: exposed per name its body names (not its parameters, not `$this`), `arrowFunction:byValue`; its entry: write |
| `$a` | read, certain, `value` |
| `$a = e` | e's effects, then write `$a`, certain, `assign`, value e |
| `$a .= e`, `+=`, … | update, certain, `assignOperator:<Concat…>` |
| `$a ??= e` | guarded read, certain, then write, possible, `assignOperator:Coalesce` |
| `$a[$i] = e`, `$o->p = e`, `$this->p = e` | read `$i` in the written place, write through `$a`/`$o`/`$this`, certain, `assign` |
| `[$a, $r[$i]] = e`, `foreach (… as [$a])` | write `$a`, write through `$r`, `list`; `$i` in the written place |
| `foreach ($x as $k => $v)` / `as &$r` | write `$k` `foreach:key`, write / bind `$v` `foreach:value` |
| `catch (E $e)` | write, certain, `catch` |
| `static $s`, `global $g` | exposed, certain, `static` / `global` |
| `$a = &$b`, `[&$d]` | bind `$b` `referenced:assign` / `referenced:arrayItem`, bind `$a` `reference` |
| `$a++`, `--$b` | update, certain, `increment:++` / `increment:--` |
| `unset($a)`, `unset($a['k'])` | unset / write through, certain, `unset` |
| `f($a)`, `$o->m($a)`, `C::s($a)`, `new C($a)` | read, possible, then at the call may-write, possible, `byReference:function`/`method`/`nullsafeMethod`/`static`/`new`; `f($a['k'])` write through, possible |
| `extract()`, one-argument `parse_str()`/`mb_parse_str()` | may-write `*`, possible, `scopeByName:<function>`; two arguments: never |
| `compact()` / `get_defined_vars()` | read `*`, possible / certain, `scopeByName` |
| `$$n` | read or write of a variable variable, possible |
| `eval`, `include`/`require` | may-write `*`, possible, `eval` / `include:<kind>` |
| `isset($a, $b['k'])`, `empty($c)`, `$d ?? e` | guarded read of the root local, `isset`/`empty`/`coalesce` |
| a first-class callable of a scope function (`extract(...)`) | the function's effect, never |

**Where it deviates from section 3's sketch**, each for a reason: a point is every node an effect happens at (a
`Variable`, an assignment, a call for its by-reference write-back), not a statement or call, so the order within a
statement is kept; point 0 is the body's entry (parameters, captures), which the sketch did not have; every effect has a
`Reason` (the construct, its variant as the detail), not only uncertain ones, since the selections need the construct
of certain effects too; `global`/`static` are `EXPOSED` (the brief's grouping; the sketch had `BIND`) and so are
closure and arrow captures in the creating body; `compact()`/`get_defined_vars()` are reads of every variable, not
`EXPOSED`; a `NEVER` effect marks a construct that looks like a scope access but is none (a first-class `extract(...)`,
a two-argument `parse_str()`, `unset()` of a place on no local, call-time `&` on no place), kept because old checks
count them; `isInWrittenPlace()` (PHPStan's `isInExpressionAssign()`) and `closuresInWrittenPlaces()` exist for the
foreach unrolling's selection. The pass is its own, not a part of `SummaryBuilder::build()`: the build itself asks it
(the unrolling), `DeclaredClasses` asks it for bodies whose summary is not needed, and it is computed only on the first
question. A direct variable argument is a possible read (a by-reference parameter does not read: `preg_match($p, $s,
$m)`), certain only with the scope tier.

**Proof.** `SelectionDifferentialTest` runs the old and the new answer of each check over every PHP file of
`tests/Unit/Fixtures`, `src` and the installed `vendor`: 2,639 files (9 more do not parse), 16,456 bodies, 133,840 decisions (64,580 body–name pairs asked of both assigned-once checks, 4,680 foreach questions) on PHP 8.4; 2,610 files, 16,151 bodies, 130,550 decisions with the PHP 7.4 profile's `vendor-php74`, **0 differences**. It asks
every body (each function-like and a file's top level as `{main}`) for every name it mentions (both assigned-once
checks), and each foreach of a body for its loop variables and for every name of the body (the unrolling's writes).
Crafted edge cases the corpus lacks (a closure inside a written place, `unset()` of a call's property, call-time `&` on a
call, `[$v::$x[1]] = 1`) agree too.

**Dependents.** A scratch copy of phpstan-nette `d4d9a3af` (its installed core is this repository's `a8118fd`, whose
`src` equals `3cf21ef`) with the new `src` over its `vendor/orisai/phpstan-trace/src`: `tests/Unit/{Tracing,
NetteTracing,Component,Forms}` and `tests/Integration/{Tracing,Component,Forms}` pass (18, 38, 181, 637 with 10 skipped
for nette/forms 3.3, 4, 117, 107 tests). The profiling application (`generate.php … 30 50 15 30 300`, one process,
`buildWorkers: 1`, `maximumNumberOfProcesses: 1`), before and after, output md5: first and cold run (`--debug`)
`238223198a2bd93ab18efa630280ab68` both, prime and warm run (result cache) `e5ab1ee42730df26f5b8e2fb434a59e8` both;
the instrumented first runs give the same 139 findings (`c45a53e6790752ec34ee674eafc5f97c`). phpstan-spaghetti uses
the core's support classes, the include contract and, in one test, `SummaryBuilder::build()`
(`Typing\SiblingTracingTest`), which passes over the new `src`; nothing else of it is touched.

**Visits.** `tools/semantics/` on the same application's first run (section 4's method, whose numbers the before
run reproduced to the visit): the core's syntax re-derived per question goes from 1,029,875 node visits (4.03 passes:
`DeclaredClasses::capturesByReference()` 513,643, `assignedOnce()` 492,596, `CallableComposition::isAssignedOnce()`
18,100) to 5,536 (0.02: `Composer::captures()`, `environment()`, not in step 1); the effects pass adds 8,356
(`VariableEffectsBuilder::walk()` 7,987 + `chain()` 369; a direct variable argument is emitted without a counted visit),
because it runs only for the bodies asked. Library syntax walks: 6,255,779 → 5,239,796 (24.48 → 20.50 passes, −16 %).
The unrolling had no literal foreach to decide here.

**The disagreement worklist for step 3b.** Each selection keeps its old answer; what PHP does is in section 1a.

| Construct | `…AsCallableComposition` | `…AsDeclaredClasses` | `…AsForeachUnrolling` |
|---|---|---|---|
| `catch (E $f)` (A1) | a write | not a write | not a write: a foreach over a literal unrolls while a catch rewrites its variable |
| `$f++` / `$f--` | `++` a write, `--` not | neither | both |
| a direct argument `m($f)` (A5) | a write, any call | not a write | a write for a function call only (`$o->m($v)`, `C::s($v)`, `new C($v)` are not) |
| `$x = &$f` (the source), `[&$f]` | a write | not a write | not a write |
| `include`, `eval` (A11) | every local | nothing | nothing |
| `extract()`, `parse_str()`, `compact()`, `get_defined_vars()` (A12) | any arity, a first-class callable included; reads count as writes | the same | nothing unless the variable is a direct argument; `mb_parse_str()` in none |
| `$$n` | any occurrence, read or write, nested closures included | any occurrence of its own body | a write or written place only |
| `global $g`, `static $s` | only the name asked | any name | any name |
| `unset()` | only the name asked | only the name asked | any `unset()`, of anything |
| a closure body writing the name (A2) | a write of the outer local | not a write | not a write, but any name inside a closure in a written place is |
| a nested closure's `use (&$f)` | a write | a write (any depth) | not a write |
| reads in a written place (`$a[$f] = 1`, A18) | not a write | not a write | a write |
| write through (`$f->p = 1`, `$f['k'] = 1`) | not a write | not a write | a write |
| the closure's own `use ($f)` | bound (needs no write) | not assigned once | — |
| PHP 8.5 `clone($f, [...])` (a `FuncCall` named `clone` in PHP-Parser) | a write (an argument) | not a write | a write (a function argument) |

**Corrections to sections 1 and 3 found while implementing.** C-unroll does not exclude closures altogether: a closure
or arrow function inside a written place (`$a[function () { return $v; }] = 1`) is walked whole, its parameters
included, and any name in it counts. C-unroll counts any `unset()`, `global` and `static`, of any name, and any
call-time `&`; it ignores `catch`. C-once ignores `$f--` but counts `$f++`. C-decl ignores the source of `$x = &$f`.
The effects are not "read off the summary build": the build needs them (the unrolling), so they are a pass of their
own, asked lazily. The 4.0-pass estimate held: 3.98 passes saved net.

The unsound ones (a certain answer can be wrong): the unrolling's `catch`, method arguments, `include`/`extract()` and
closure-captured references; `DeclaredClasses`' `catch` (A1), arguments (A5) and `include` (A11). The conservative
ones: `compact()`/`get_defined_vars()` and two-argument `parse_str()` counted as writes, reads in written places, any
`global`/`static`/`unset()`.

### Step 2's requests and step 3 landed (2026-11-30)

phpstan-spaghetti's step 2 kept a leftover traversal (`Seam\Effects\Residue`) for six cases the effects could not answer
(its `docs/internals/variable-effects-inventory.md`); the core answers them now, each as general API with per-construct
tests (`PlaceTest`, `ScopeAccessTest`, `DeclarationAndAnnotationTest`). Nothing consumes them yet.

| Request | Answer |
|---|---|
| 1. `@var T $x` doc tags | `VariableEffects::annotations()`: kind `annotated`, reason `varTag` (detail `var`/`phpstan-var`/`psalm-var`), certain, `getAnnotatedType()` the type as written (`@var $x T` too), at the outermost node carrying the doc comment (PHP-Parser hands one comment to the statement and to the nodes starting with it: one annotation per tag). A list of its own and a kind of its own, not a read: no value flows and it is no write either, and every existing selection (the core's three, spaghetti's) chooses by kind and reason, so a new read would change them silently; a consumer counting "the variable is named here" (R-names) includes the list explicitly. |
| 2. and 5. declarations | `VariableEffects::declarations()`: the named functions, the methods of the classes (anonymous ones included) and the closures and arrow functions of the body, in walk order, without the bodies nested in them; `Declaration::effects()` computes a body when asked. Listing 40 closures computes no body; an arrow function is computed with the body creating it, which needs its captures (as before). `closures()` still computes (its users need the effects). |
| 3. the place of an effect | `VariableEffect::getPlace()`: `Place` = a base (a `Variable`, or what no local holds: a call's result, a static property's class, a temporary) and `PlaceStep`s outwards (offset, append, property, nullsafe property, static property), each with its constant key (string, int, a negative int literal) or the dynamic expression. A read carries the place of the fetch chain its local roots (`$a['k']['l']`; `$o->p` of `$o->p->m()`). `VariableEffects::globals()`: the effects on variables of the global scope, `isGlobal()`: `$GLOBALS['x'] = …` writes global `x` (deeper: a write through it), reads, `isset()` (guarded), `unset()`, `=&` (bind), a by-reference argument (may write), `$GLOBALS[$k]` (a global named at run time), `$GLOBALS` as a whole (a read of every global), `global $x` (binds global `x`); the local effects on `$GLOBALS` are unchanged. The same `Place` is what identity and local shapes (steps 6–9) key on. |
| 4. scope access by name | Below; the analysed PHP version is an input, `VariableEffects::of($node, ?int $phpVersionId)` (memoised per node and version); without a version, an effect whose existence depends on it is possible. |
| 6. rootless targets | `VariableEffect::STORE` (no name, no variable) with the place, for every written place no local holds: `[$o->m()->p] = $x` (`$o` read, a store at `($o->m())->p`), `C::$p['k'] = 1`, `unset(f()->p)`, a foreach or list target, a by-reference argument `f([$a][0])` (possible). |

**Scope access, verified per version** (scratch scripts run on PHP 7.1, 7.4, 8.4, 8.5):

- `assert('$x = 2')` (a string literal, an interpolated string, a concatenation): read and may write every variable,
  reason `assert`, possible below 8.0 (7.1 and 7.4 evaluate the code in the caller's scope: `$x` is 2; deprecated since
  7.2), never from 8.0 (a string is a value: `$x` stays 1). Assertions compiled out (`zend.assertions=-1`) evaluate
  nothing, so the flow puts an `assert()` call, its arguments included, on a branch.
- `call_user_func('extract', $a)`, `call_user_func_array('compact', ['a'])` and the other scope functions: PHP compiles
  them as a direct call (`zend_compile_func_cuf()`/`zend_compile_func_cufa()` of `Zend/zend_compile.c`, tried by
  `zend_try_compile_special_func()` only for a call resolved at compile time: fully qualified or outside a namespace) of
  a string literal not starting with `\`, and the function then runs in the caller's scope on every version:
  `call_user_func('extract', ['a' => 1])` sets `$a` on 8.4 and 8.5 too. Otherwise the call is dynamic — an unqualified
  `call_user_func()` in a namespace, `'\extract'`, `$f = 'extract'; $f(…)`, `array_map('extract', …)` — and PHP refuses it
  since 7.1 (`zend_forbid_dynamic_call()`, RFC "Forbid dynamic calls to scope introspection functions"): a warning and
  no effect on 7.1–7.4, `Error: Cannot call extract() dynamically` from 8.0. Effects: compiled, the function's own with
  reason `callUserFunc:<function>`; dynamic, possible below 7.1 (and without a version), never from 7.1; a
  `call_user_func_array()` whose arguments are not a literal array reads or may write every variable. The name's
  resolution is PHP-Parser's `NameResolver`'s (`FullyQualified`, or a `Name` without `namespacedName`).
- `func_get_args()`: a certain read of every parameter (PHP 7 gives their current values); `func_get_arg(1)` of that
  parameter (the variadic one from its position on), `func_get_arg($i)` a possible read of each; reason `funcGetArgs`.
- one-argument `parse_str()`/`mb_parse_str()`: possible below 8.0, never from 8.0 (`ArgumentCountError`).
- `get_defined_vars()` unchanged; `$GLOBALS`, request 3.

**The owner-approved answers to step 1's questions** (design-rulings.md): PHP 8.5's `clone($o, [...])` reads `$o` (and a
variable passed as the properties) certainly, reason `cloneWith`, and may write nothing; the may-write it had stays as a
never-tier look-alike for the old checks. `compact('a', ['b'])` reads exactly `a` and `b`, certainly; an argument that
is not literal reads every variable; the old read of every variable stays, never-tier, for the old checks. The
look-alikes for step 3b: a first-class scope function, a two-argument `parse_str()`, `unset()` of a place no local holds,
call-time `&` on no place, clone-with's may-write, `compact()`'s read of every variable with literal names.

**Step 3, the core side: the control flow** (`VariableEffects::flow()`, `Facts\ControlFlow`, public): built in the same
pass as the effects and kept with them, so one walk builds both and no query walks syntax. Blocks of effects run in
order; each block has successors and, inside a try, the handler an exception goes to; a position is a block and how many
of its effects ran. Every statement and expression the body evaluates has a position before and after it, a variable
read the position PHP reads it at.

| Construct | Flow |
|---|---|
| order inside a statement | left to right; the right side of an assignment before the store, a destructuring's value before its targets (in order), the receiver before the arguments, the arguments in order, a by-reference write-back after the call; **a local used directly as an operand of a binary operator is read when the operation runs**, after the other operand (`$x + ($x = 5)` is 10; not for `&&`, `\|\|`, `??`, `and`, `or`, `\|>`); **in a fetch chain on a local the local and the offsets that are locals are read after the other offsets and names** (PHP delays the fetches: `$a[($a = …) ? 'k' : 'k']` reads the new `$a`), in a written place after the right side (`$b[$i] = ($i = 2)` writes key 2) — verified on 7.4, 8.4, 8.5 |
| `&&`, `\|\|`, `and`, `or`, `??`, `?:`, ternary | the right operand (each branch) runs on some runs |
| `??=` | a guarded read, then the value and the write on a branch: there the write is certain |
| nullsafe | on null the rest of the chain is skipped (`$a?->b()->c($x = 1)`) |
| `assert()` | its call and arguments on a branch |
| if / elseif / else | each condition after the earlier ones, its arm after it |
| switch | the subject once — a local subject is re-read at each comparison (PHP compares the variable: `switch ($x) { case ($x = 2): }` matches) —, the cases' expressions in order until one matches, fall-through into the next case, the default after all comparisons; `break` and `continue` end it |
| match | the subject as switch's; the arms' conditions in order, one arm's body; no default arm: an `UnhandledMatchError` thrown |
| while, for | the condition before every iteration, the body back to it (a `for`'s step expressions between); a `for` without a condition leaves only by `break` |
| do-while | the body first, the condition after each iteration |
| foreach | the subject once; the key and value written at the head of each iteration; may iterate zero times |
| break / continue n | to after / to the condition (a `for`'s step) of the n-th loop or switch, through the finally blocks between |
| return, throw (statement or expression), exit/die | end the path; return and throw through the finally blocks between, exit not |
| try / catch | every position of the try — before and after each effect and each call or include, which may throw without an effect of its own — may continue in its catches; a catch takes a thrown `new C` certainly when it names `C` or `Throwable` (the first such catch; the syntax tier knows no hierarchy), possibly when it names another class; an exception no catch certainly takes goes on to the finally or outward; the catch variable is written at the catch's entry |
| finally | on every way out: normal end, return, break, continue, an exception (explicit or implicit); one finally block, whose continuations are united (a return's path may continue after the try: over-approximated) |
| `goto` | the body is open: every answer possible |
| closures, arrow functions | created only; their bodies are flows of their own |

Queries (`Node|Point` for a position: before a node, after it):

- `reachingWrites($at, $name)`, `reachingWritesBefore($effect)`: the writes that may be the last before the point,
  `ReachingWrites` of `ReachingWrite` (an effect, or null: undefined at the body's entry). A write (certain, or on the
  branch that makes it), an update, an unset, a bind, `global` and `static` replace; a may-write, a possible write, an
  effect on every variable (include, eval, `extract()`, …) and a variable variable's write add; a write through an
  undefined or unset variable defines it (`$a[] = 1`), through a defined one it modifies the value an earlier write gave
  (no reaching write); never-tier effects do not happen. CERTAIN only for the sole reaching write, and never when the
  variable is bound by reference anywhere in the body (`=&` either side, `global`, `static`, a by-reference parameter,
  `foreach` by reference, `use (&$x)`: a call may change it) or the body has `goto` (`getPartial()` says why).
  `getUndefined()`: whether the variable may be undefined there.
- `reaches($from, $to)`: whether `$to` runs after `$from` ran: on every path ending the body (return, end, throw, exit;
  an exception the body does not catch is not a path, "given the calls return"), on some, on none.
- `ranBefore($earlier, $at)`: whether `$earlier` ran on every path from the entry to `$at`, some, none.
- `changedBetween($from, $to, $name, $throughs = false)`: written, updated, unset, bound or maybe written (with
  `$throughs`, written through too) on every path between, some, none.
- `stoppingPoints()`: the end, each return, throw (with how surely a catch of the body takes it) and exit, with whether
  the entry reaches it.

**Complexity** (`ControlFlowTest::testTheStructureIsBuiltOnceAndQueriesWalkNoSyntax`): the builder's node visits
(`VariableEffectsBuilder::visits()`) do not change over 450 queries after the build; a variable's reaching writes are
computed once (`ControlFlow::reachingComputed()`); `flow()` is the same object each time.

**Differential check** (`ControlFlowDifferentialTest`): bodies generated from a seed (`GeneratedBodies`: every
construct above, nested three deep, writes through a logging call, by-reference may-writes, calls that may throw,
`match` and nullsafe on PHP 8) are run for every input of 8 bits (conditions, subjects, iteration counts) and compared
with the facts: a write a marker observes that the reaching writes exclude, a certain answer an observation contradicts,
a marker reaching or running before another against `reaches()`/`ranBefore()`, a write between two markers against
`changedBetween()`. Seed 20261130: 300 bodies, 76,800 runs, 18,750 checks, **0 differences**, 464 reaching sets with a
write never observed (the over-approximation). Seeds 1–6 with 1,000–1,500 bodies each: 0 differences. It bites: without
the implicit exception edges it reports 714 differences, without switch fall-through 3,589, without a loop's back edge
3,418, with a may-write replacing 123. It found three missing exception edges while being written (the try's start, a
finally's own blocks, a call with no effect between two markers).

**Proof of no change.** The effects of step 1 are unchanged but for the approved items: `SelectionDifferentialTest` over
2,646 files, 16,573 bodies, 135,302 decisions, 0 differences. phpstan-spaghetti's `tests/Unit/Seam` (146 tests, its
selections' differential and edge cases) pass over the new `src` (a scratch copy). The profiling application
(`generate.php … 30 50 15 30 300`, one process, `buildWorkers: 1`) before (`a072699`) and after: the same 139 findings
(identical output but for the scratch paths), core walks 12,620 and path entries 15,864 both; the effects pass 8,356 →
8,207 counted visits (`walk()` 7,987 → 7,689, `chain()` 369, `readChain()` 149 calls: a read chain is entered once, its
links not walked one by one), library syntax walks 5,239,796 → 5,239,647; nothing asks the flow there yet (`ControlFlow::
in()`/`reach()` 0 calls). Peak memory 511,404 → 515,812 KB (one run each). The walks' "AST nodes walked" column moved
(471,380 → 474,510) with equal walks and bodies: `Gsx::size()` memoises by `spl_object_id()`, which the freed and
reused nodes make depend on allocation (a measurement artefact).

**Validated against the consumers** (scratch, nothing committed): `ReadPoint::writesOf()` and `changedBetween()` over
phpstan-nette's fixtures (1,397 files, 3,411 bodies; 3,876 write sets; 65,189 questions between top-level statements up
to three apart), and spaghetti's `OutputWriters::writes()` attribution (what a top-level statement leaves, before a
throw expression) over its fixtures (380 files, 865 statements, 18 throws, 777 decisions; 57 differences), each against
a selection over the facts. The differences, the input for the consumer rewrites and step 3b:

| Consumer | Example | Old | New | Class | Count |
|---|---|---|---|---|---|
| `writesOf()` | `$form->foo = 1;` | a write of `$form` (A3) | a write through it | old wrong | 118 |
| `changedBetween()` | `$x->m($form)`, `f($form)`, `C::s($form)`, `new C($form)` between | not changed | possibly (A5) | tier: the scope tier resolves by-reference parameters | 1,271 |
| `changedBetween()` | `foreach ($others as $form)`, `[$form] = …`, `catch (E $form)`, `$i++`, `include`, `extract()`, `$f = &$form` between | not changed | changed (A4) | old wrong | 613 |
| `changedBetween()` | `set_error_handler(function () use (&$warned) {…})` before, no write between | not changed | possibly (a call may run the closure) | old wrong (unsound) | 715 |
| `changedBetween()` | `unset($other)` between | every variable changed | only `$other` | old conservative | 467 |
| `changedBetween()` | `unset($items['k'])` between | every variable changed | `$items` written through (with `$throughs`) | old conservative | 32 |
| `changedBetween()` | `$form->onSuccess[] = function () { $values = …; };` between | `$values` changed (A2) | not | old wrong | 65 |
| `changedBetween()` | `$form->removeComponent($c)` between | every variable changed | not a variable effect | domain event (identity, step 6) | 28 |
| attribution | `unset($gone);` | the earlier write | the unset: undefined | old wrong | 12 |
| attribution | `$seen[] = $x;` on a defined `$seen` | the append replaces | a modification, the earlier write still reaches | definition (question 1) | 4 |
| attribution | `$title ??= 'none';` | replaces | possibly | old wrong (F9) | 2 |
| attribution | `global $g;`, `static $s;`, `$b = &$t` (of `$t`) | nothing | binds | old wrong | 7 |
| attribution | `include 'x.php';` | nothing (leave markers) | may write every variable | handled by spaghetti's include markers | 19 |
| attribution | `dumpType($form['email'])`, `preg_match($p, $s, $_GET['m'])` | nothing | possibly written through | tier (by-reference) | 11 |
| attribution | `$matched = match (true) { ($m = f()) === false => …, … };` | `$m` possibly | certainly: the first arm's condition always runs | old imprecise | 1 |
| attribution | `$object->property = 'x';` on an undefined `$object` | nothing | defined (or Error) | old wrong | 1 |

Throw expressions: 0 differences (spaghetti's throw-writes code models the order inside a statement the same way).

**Where the study and the brief were wrong.** "Left-to-right operands": a local used directly as an operand is read
when the operation runs, a fetch chain's local after its offsets, a switch or match subject at each comparison.
"`call_user_func('extract', $a)` throws on PHP 8": only a dynamic call does; a literal name compiles to a direct call on
every version. The sketch's queries take points, but points exist only where effects happen: the queries take any node
the body evaluates (or a point). The sketch's arms with dead branches need the scope tier (step 4/5), not this one.
Implicit exceptions are not "a call that may throw": any position between effects and calls of a try reaches its
catches.

**Questions for the owner.**

1. A write through an offset (`$seen[] = $x`) is a modification of the value an earlier write gave, not a reaching write.
   spaghetti's attribution takes the append as the write that gives `$seen` its type. Proposal: the core keeps
   "modification"; attribution selects writes through too (`changedBetween(…, true)` and a reaching-writes flag).
2. Any by-reference binding of a variable in the body (`use (&$x)` of a closure handed anywhere, `global`, `static`)
   makes every answer about it possible. Proposal: keep it until identity (step 6) knows where the closure is held and
   when it may run.
3. One finally block serves every way out, so a path that returned may continue after the try. Proposal: keep (sound)
   unless a consumer's answer needs it; duplicating the finally per continuation is the fix.
4. Literal conditions (`while (true)`, `if (false)`) are not decided at the syntax tier. Proposal: leave them to the scope
   tier (steps 4–5) rather than a second constant evaluator.
5. An annotation is at its statement; `/** @var T $x */ $x = make();` types the write, on another statement it types the
   variable before it. Proposal: the core states the position, the consumer (PHPStan's rule) the meaning.
6. An implicit exception is a position of its own only at a call or an include; `$a / $b` with no effect around shares a
   position with its neighbours. Proposal: accept for the syntax tier.
7. `assert($code)` with a variable is not code at the syntax tier (the scope tier knows a string type). Proposal: accept.

### The first consumer's requests landed (2026-11-30)

phpstan-spaghetti (`802e8c0`) reads only the core's effects for its per-file read and write sets and pinned what they do
not locate (`SelectionEdgeCaseTest::testTheSelectionsCannotYetAnswerWhatTheEffectsDoNotLocate`, 11 cases) and what its
output writers need from the reaching writes (its `variable-effects-inventory.md`, "Step 3"). Each answer is general
API with per-construct tests; the existing selections are unchanged (`SelectionDifferentialTest` 0 differences).

| Request | Answer |
|---|---|
| doc tags on nodes the pass does not walk | `annotations()` lists a tag on any node the body evaluates: a statement, an expression, an argument (`f(/** @var int $a */ $x)`), a named argument's value, an array or list item, a match arm, an `elseif`/`else`/`case`/`catch`/`finally`, a catch, `global` or `static` variable, an `unset()`, `isset()`, `foreach` or reference target, a parameter or closure use (in the function-like's own body, at its entry). The point's node is the node carrying the comment (PHP-Parser hands it to exactly one node), points are numbered in evaluation order, and `ControlFlow::before()`/`after()` answer for the carrier. `AnnotationCoverageTest` checks every tag of the corpus (fixtures, `src`, vendor) is annotated once, at its node. |
| property hooks | `VariableEffects::of()` takes a `PropertyHook` (PHP 8.4): its parameters, the implicit `$value` of a `set` without one (write, reason `parameter`, detail `implicit`, no variable node), a block body, a short `get => e` (a return of e), a short `set => e` (e's effects; the store into the backing property names no local and is no effect), an abstract hook (no body). `declarations()` lists hooks as `Declaration::PROPERTY_HOOK` with their class, in source order: a property's hooks where the property is, a promoted property's after its constructor. Parsing needs PHP-Parser 5 (every profile has 5.9), not PHP 8.4. |
| calls that only look like scope access | No effect where PHP does nothing (no never-tier look-alike): `Foo\extract()` is a user function, `call_user_func('compact')` and `call_user_func_array('compact', [])` read nothing, `call_user_func('assert', 1)` evaluates no code. `VariableEffects::calls()` lists every call site (`Facts\Call`): kind (`function`, `method`, `nullsafeMethod`, `static`, `new`), the node, the callee (a function's `Name` or name expression, a method's receiver, a class), the name, the function candidates in PHP's order (`N\f`, then `f` for an unqualified name in a namespace), the class of a static call or `new` (resolved; `self`/`static`/`parent` as written), the arguments with their call-time syntax (`&`, `...`, a name), first-class callables; in the order the calls run (after the receiver and the arguments). Names come from PHP-Parser's `NameResolver` (PHPStan's parse); a name it did not resolve is taken in the namespace the walk of a top level is in, and so is the compile-time check of `call_user_func()`. |
| reaching writes with what a consumer knows | `Facts\Assumptions`: immutable, `Assumptions::none()->with($operation, $name, Tier::CERTAIN \| POSSIBLE \| NEVER)` for a call, `new`, include or eval of the body; `reachingWrites($at, $name, $assumptions)`, `reachingWritesBefore()` and `changedBetween(…, $throughs, $assumptions)` take it. An assumption replaces the operation's own effects on that variable (an include's may-write of every variable, a by-reference argument's may-write): CERTAIN replaces what reached, POSSIBLE adds, NEVER removes. A `ReachingWrite` of an assumption has no effect and names the operation (`getAssumedAt()`). Answers are memoised per object (`ControlFlow::reachingComputed()`: one object, 20 queries, one computation per variable); `digest()` keys stores (operations by type and file position, the names, the tiers). A node that is no operation of the body is refused. The same object will carry step 6's domain call effects. |
| modifications | `reachingWrites($at, $name, null, true)`: a write through an offset or property of a defined value is listed after the write it modifies, which still reaches (`$seen = []; $seen[] = $x;` gives both, the append `isThrough()`); without `$throughs` the core's fact is unchanged. With throughs every write is POSSIBLE unless it is the only one. |
| bindings | `$b = &$t` (of `$t`: a bind, reason `referenced`), `static $s` and `global $g` (exposed, reasons `static`/`global`) are reaching writes with their own point, so a consumer names the binding line; the answer is partial (reason `reference`). |

**Scope access by name, per analysed PHP version** (the compile-time rules of `Zend/zend_compile.c` and the 7.1 RFC
"Forbid dynamic calls to scope introspection functions", applied to every function reaching the caller's scope:
`extract`, `parse_str`/`mb_parse_str` of one argument, `compact`, `get_defined_vars`, `func_get_args`, `func_get_arg`,
`assert` of code; checked on 7.1, 7.4, 8.4, 8.5):

| Call | no version | 7.1–7.4 | 8.0 and later |
|---|---|---|---|
| `extract($a)`, `\extract($a)`, unqualified in a namespace (runtime fallback, not dynamic) | may write every variable | the same | the same |
| `Foo\extract()` (qualified: a user function) | nothing | nothing | nothing |
| `compact('a', ['b'])` | reads `a`, `b` | the same | the same |
| `parse_str($s)`, `mb_parse_str($s)` | may write every variable (possible) | the same | nothing (`ArgumentCountError`) |
| `assert('$x = 1')` (code as a string literal, interpolation or concatenation) | reads, may write every variable (possible) | the same | nothing (a string is a value) |
| `call_user_func('extract', $a)` compiled (fully qualified or outside a namespace, name not starting with `\`) | as `extract($a)` | the same | the same |
| `call_user_func('extract', $a)` dynamic (unqualified in a namespace, `'\extract'`) | may write every variable (possible) | nothing (warning) | nothing (`Error`) |
| `call_user_func('compact')`, `call_user_func_array('compact', [])`, `call_user_func('assert', 1)` | nothing | nothing | nothing |
| `call_user_func_array('compact', $args)` compiled, arguments not literal | reads every variable | the same | the same |
| `$f = 'extract'; $f($a)`, `array_map('extract', …)` | not modelled (a call through a value) | nothing (forbidden) | nothing (`Error`) |

An unqualified scope function in a namespace is taken as the global one (a namespaced function of the same name
shadowing it is not considered at the syntax tier).

**Changed public signatures** (no release; the dependents are updated by the coordinator):

- `VariableEffects::of($node, ?int $phpVersionId = null)`: `$node` also a `PropertyHook`; `getNode()`,
  `Declaration::__construct()`'s `$node` and `Declaration::getNode()` return or take a `PropertyHook` too.
- `VariableEffects::__construct()`: a new `array $calls` parameter before `$flow`; `$flow` holds `operations` and
  `operationOrder` (built by the core only).
- `ControlFlow::reachingWrites($at, $name, ?Assumptions $assumptions = null, bool $throughs = false)`,
  `reachingWritesBefore($effect, ?string $name = null, ?Assumptions $assumptions = null, bool $throughs = false)`,
  `changedBetween($from, $to, $name, bool $throughs = false, ?Assumptions $assumptions = null)`; the constructor's
  `$flow` as above.
- `ReachingWrite::__construct($effect, $tier, ?Node $assumedAt = null)`; `isUndefined()` is false for an assumed write.
- Added: `Facts\Call`, `Facts\Assumptions`, `VariableEffects::calls()`, `Declaration::PROPERTY_HOOK`,
  `ReachingWrite::getAssumedAt()`/`isThrough()`, `ControlFlow::OPERATION`.
- Behaviour: annotations of a body now include tags on nodes it does not walk (spaghetti's R-names gain the 4 pinned
  cases); point ids after such a tag shift by one (points are body-internal); a `call_user_func()` in the namespace of a
  top level parsed without `NameResolver` is dynamic (was compiled).

### Step 4, the core side: the scope tier (2026-11-30)

The syntax tier leaves open what PHPStan knows: which by-reference arguments a call really writes, which calls never
return, which conditions are decided. A consumer that already runs a PHPStan walk over a body feeds those answers into
the body's facts; the facts then answer at the scope tier. Nothing consumes the tier yet.

**The contract.** `VariableEffects::scope()` gives the body's `Facts\ScopeFacts` (the sketch's `ScopeSink`), one per
facts object, kept with it and so released with the AST. The syntax tier is unchanged: `effects()` and `flow()` answer
as before whatever was fed. The scope tier is a view: `ScopeFacts::effects()` (the same effects in the same order, those
a fed call resolves changed) and `ScopeFacts::flow()` (a `ControlFlow` over them in which a call that never returns ends
its path); with nothing fed they answer as the syntax tier. Every answer is a function of the syntax facts and the set
of answers fed, never of the order they were fed in or of which consumer fed them.

| Fed | Syntax tier | Scope tier |
|---|---|---|
| a by-value parameter (`byValue($r)`, `$h->byValue($d)`, an argument no declared parameter takes) | `$r` read POSSIBLE, may-write POSSIBLE | read CERTAIN, may-write NEVER |
| a by-reference parameter with an out type (`@param-out`, a stub's or the signature map's, a parameter-out extension: `preg_match($p, $s, $m)`) | read POSSIBLE, may-write POSSIBLE | read NEVER, WRITE CERTAIN (replaces what reached) |
| a by-reference parameter without one (`getimagesize('x', $info)`, `unpromised($q)`, a method's, a static method's, a constructor's) | the same | read NEVER (the parameter creates the variable) or CERTAIN (it reads it, `sort()`), may-write POSSIBLE |
| a write through a place (`f($a['k'])`), a store (`f(C::$p)`) | write through / store POSSIBLE | as the write above: CERTAIN, POSSIBLE or NEVER |
| a call that never returns (an explicit `never` type: `@return never`, `never`, PHPStan's own) | the path goes on | the path ends at the call: a `StoppingPoint::NEVER_CALL`, writes before it do not reach what follows, `reaches()` from it is NEVER |
| an unresolved callee, an unpacked argument, a first-class callable (`f(...)`, which calls nothing) | — | unchanged |
| a condition always true or false (`If_`, `ElseIf_`, `While_`, a `for`'s last condition, a ternary) | — | kept and digested; used since step 5 ([below](#step-5-the-core-side-phpstan-decides-what-the-syntax-cannot-2026-11-30)) |

**Monotone and order-independent.** Feeding refines only what the syntax tier left POSSIBLE: a CERTAIN or NEVER
syntax-tier effect (a clone-with's read, `compact()`'s literal names, a look-alike) is never changed. Two answers for one
call join (`CallScope::join()`, commutative and associative): equal answers are one answer; a disagreeing tier becomes
POSSIBLE, the callee unresolved unless both resolved it, an out type kept only when both had it, an argument only one
answer has dropped, and the answer carries the reason `scopeDisagreement`; a condition fed true and false is POSSIBLE.
`ScopeFactsTest` pins it: two orders give one digest and one answer, a disagreement joins, a CERTAIN syntax effect stays.

**Store keys.** `ScopeFacts::isScoped()` (anything fed) and `ScopeFacts::digest()` (what was fed, by the nodes' file
positions, the answers' canonical keys) are part of every key of anything stored from scope-tier answers, beside the
facts' version and `Assumptions::digest()`. The scoped effects and flow are memoised per digest.

**The feeder.** `Facts\ScopeFeed` (service `orisai.trace.scopeFeed`): `feed(Node $node, Scope $scope, VariableEffects
$facts)` from a rule, collector or node callback the consumer already runs; it takes the body's own calls (a declared
function-like's are skipped; PHPStan's first-class callable nodes stand for their calls) and conditions. It uses PHPStan's
public API only: `Scope::getType()`/`getMethodReflection()`/`resolveTypeByName()`/`resolveName()`, `ReflectionProvider`,
`ParametersAcceptorSelector::selectFromArgs()`, `ParameterReflection::passedByReference()`,
`ExtendedParameterReflection::getOutType()`, the parameter-out extensions by their tags (`Container::getServicesByTag()`),
`NeverType::isExplicit()`, the `*CallableNode` virtual nodes (`@api`, an instanceof the `phpstanApi` rule asks to
justify). PHPStan's internal by-reference write-back node (`VariableAssignNode`) is not needed for the tiers: the write
follows from the parameter's reflection (since step 5 one adapter reads it for the separate fact "PHPStan wrote the
argument back", below). `ScopeFeedTest` runs it through PHPStan's `RuleTestCase` with a
probe rule (`ScopeFeedProbeRule`) over `Fixtures/ScopeFeed`: `preg_match` (out type), `getimagesize` (none), user
functions with and without `@param-out` and by value, a method, a static method, a constructor, an extra argument, a
`never` function ending a path, an unresolved callee, a first-class callable (PHP 8.1 and later).

**Re-validated against `ReadPoint::changedBetween()`** (the last round's scratch check, now inside a PHPStan walk of
phpstan-nette's fixtures with the scope tier fed by `ScopeFeed`: 1,398 files, 65,402 questions between top-level
statements up to three apart): of the **1,273** differences whose only cause is a by-reference may-write (1,271 on the
last round's raw parse), **1,000 are exact** at the scope tier (the argument is passed by value: `$x->m($form)`,
`new C($form)`, `getComponents($deep)` with no declared parameter). **273 remain**: 172 where every call between has a
callee PHPStan does not resolve in the fixtures (undefined functions and classes, `dumpType()`), 76 where such a call
sits beside resolved ones, 25 where PHP may indeed write (`settype($typed, 'string')`, a by-reference parameter) or the
argument is unpacked (`getComponent(...$args)`). All differences: 3,197 at the syntax tier, 2,199 at the scope tier;
the scope tier changes 1,008 answers, all from "possibly changed" to "not changed".

**Dependents.** Nothing consumes the tier: the profiling application (`generate.php … 30 50 15 30 300`, one process,
`buildWorkers: 1`, `maximumNumberOfProcesses: 1`, first run with `--debug`) gives output md5
`b8cb0df8a7c39e16e5cb9909aa6bba73` with the core of `a2e177e` and with this round's (`src` and `extension.neon`
overlaid on a scratch copy of phpstan-nette `6e271632`). phpstan-spaghetti `802e8c0`'s `tests/Unit/Seam` over this
round's `src`: 167 of 171 pass; the 4 failing are its pins of the doc tags the core did not locate
(`testTheSelectionsCannotYetAnswerWhatTheEffectsDoNotLocate`: argument, match arm, arrow function parameter, array
item), which the selections now answer as the old visitors did; its 7 call pins wait for `calls()`.

**Changed public signatures** (step 4): `ControlFlow::__construct($node, $effects, $flow, array $neverCalls = [])` (the
`$flow` array holds `arguments`); added `VariableEffects::scope()`, `ControlFlow::knows()`, `StoppingPoint::NEVER_CALL`,
`Facts\{ScopeFacts, ScopeFeed, CallScope, ArgumentScope}`; internal: `VariableEffect::withScope()`,
`VariableEffects::argumentEffects()`, `VariableEffects::scopedFlow()`.

**Open, with examples, for the owner.**

1. A by-reference argument without an out type stays a possible write; PHP defines an undefined variable passed by
   reference (as `null`), so after `unpromised($q)` `$q` is defined, but the scope tier still lists the undefined entry
   among the reaching writes. Proposal: a by-reference parameter that creates the variable removes "undefined" (the
   call defines it) while keeping the earlier write.
2. A by-reference parameter PHPStan models itself without an out type (`sort($a)`, `end($a)`) is a possible write; the
   consumer's `ByReferencePromise` counts it as promised. Proposal: keep possible (`end()` does not change the value);
   a model that wants it certain states it through `Assumptions`.
3. The scope tier resolves the arguments of the body's own effects, not `globals()` (`f($GLOBALS['x'])`). Proposal:
   extend when a consumer asks.
4. Which walk feeds a body is the consumer's (decision 6.4 recommends every first-party body through one scope pass per
   body); the facts only guarantee that answers and keys say what was fed.

### Step 5, the core side: PHPStan decides what the syntax cannot (2026-11-30)

**The consumer's requests first** (phpstan-spaghetti `b85090b` adopted the flow in its step 3; each general, tested,
`SelectionDifferentialTest` and `ControlFlowDifferentialTest` unchanged at 0 differences):

| Request | Answer |
|---|---|
| reaching writes at the exits without a node | `ControlFlow::reachingWritesAtExit($name, $assumptions, $throughs)`: every way the body ends (its end, a return, an exit, a throw no catch of the body takes, a call that never returns; an exception a call throws past every catch is not an end); `reachingWritesAtStop(StoppingPoint $stop, …)` per stopping point of the same flow (a return after its value, the end after the last statement). `StoppingPoint` carries its positions (internal `getPositions()`). `ControlFlowTest::testTheWritesAtTheExitsNeedNoNodeToPointAt`. |
| what the feed knows of a by-reference argument, as separate facts | `ArgumentScope::getPassing()` (`BY_VALUE`, `CREATES_VARIABLE`, `READS_ARGUMENT`: PHPStan's `passedByReference()` kind; null when feeds disagreed), `isByReference()`, `getOutTypeSource()` (`OUT_EXTENSION` a parameter-out extension, `OUT_PARAM_OUT` a callee's own or stubbed `@param-out` of a function or method not built in, `OUT_BUILTIN` the signature map or a stub of a built-in; PHPStan's precedence, extension first), `isWrittenBack()`. The last has no public API: PHPStan writes an argument back through `AssignHandler::processVirtualAssign()`, the rule-visible result being the internal `VariableAssignNode` whose variable is the argument's own node, for every `createsNewVariable` parameter (`ArgumentsHandler`) and for the built-ins it models itself (`FuncCallScopeEffectsHelper`: `sort()`, `rsort()`, `usort()`, the `*sort` family, `array_push()`/`array_unshift()` with two arguments, `array_pop()`, `array_shift()`, `shuffle()`, `array_splice()`, `array_walk()`), not `end()` or `reset()` (`readsArgument`, not modelled). `passedByReference()` alone cannot tell (`sort()` reads its argument yet is written back, `settype()` reads it and is not), so it is read through ONE adapter, `Facts\WriteBackAdapter` (internal, the only use of the node, `phpstanApi.class`/`phpstanApi.method` ignored there), and paired by node identity with the call's argument (`ScopeFacts::feedWriteBack()`, order-independent with the call's feed). Tier rules unchanged: `sort()` and `end()` stay a POSSIBLE write. `ScopeFeedTest` (`modelled()`): `sort` back, `end` not, `array_push` back, `settype` not, `preg_match` out from an extension. |
| the feed injectable | `orisai.trace.scopeFeed` is autowired: by name (`@orisai.trace.scopeFeed`, as `@orisai.trace.openQuestions`) or by type (`ExtensionTest`). |
| the order limit | `ScopeFacts`' contract: an answer is a function of what was fed when it is asked; a query mid-walk sees the calls and conditions not reached yet at the syntax tier (sound, possibly less precise). The recommended use is two-phase: feed the body's whole walk, then ask. `ScopeFacts::complete()`/`isComplete()` (it changes no answer); `ScopeFeed` marks it at PHPStan's return statements node of the body (function, method, closure, property hook); a file's top level or an arrow function is marked by the consumer. |
| the owner-pending defaults (design-rulings.md, "The scope tier's open questions of step 4") | A by-reference argument without an out type defines the variable: `unpromised($q); echo $q;` reaches the call's may-write only, CERTAIN (was "undefined, may-write"); `$q = 1; unpromised($q);` reaches both. With throughs, the only base write on every path is CERTAIN (`$seen = []; $seen[] = $x;`: the write CERTAIN, the append POSSIBLE); a write through that defined an undefined variable is a base write (`if ($c) { $s = []; } $s[] = 1;` stays POSSIBLE). `sort`/`end`-style parameters stay POSSIBLE. |

**Dead arms.** Every edge of the flow a condition's outcome takes is labelled by the builder (`VariableEffectsBuilder::
label()`, kept in the flow data, internal): an `if`/`elseif` condition (its arm, the next `elseif`, the `else` or the
way past), a ternary's (full and short), the left side of `&&`, `||`, `and`, `or` (the right operand runs or not), the
left side of `??` (set and not null: the right side is dead), a `while`'s, `do-while`'s and `for`'s (last) condition,
a `match` arm's condition (identical to the subject) and a `switch` case's (equal, PHP's loose comparison). The scope
tier's flow (`ScopeFacts::flow()`) removes the edges of an outcome the condition never has; the syntax tier never
changes. Writes in a dead arm reach nothing, the writes it would have replaced still reach, and a `never` call inside
a dead arm ends nothing (`ScopeFactsTest::testANeverCallInADeadArmEndsNothing`: its stopping point runs NEVER, the
echo after the `if` runs CERTAIN). `ControlFlow::runs($node)` answers whether a node runs at all (NEVER in a dead arm or
after a stopping point). `instanceof` narrowing is a condition like any other (`$d instanceof \DateTimeInterface` of a
`\DateTime` is always true natively). Not labelled: nullsafe short-circuits, `??=`, `assert()`'s branch.

**Loops that run.** A loop's first iteration is decided where the loop starts: a `while` at its statement's scope (the
entry scope PHPStan hands the `While_` callback), a `for` only without an initialisation (PHPStan hands the `For_`
callback the scope before it, and no public node carries the scope after it), a `foreach` by its iterated expression
(`isIterableAtLeastOnce()`: yes runs, no never). A loop that never runs loses the way into its body. A loop whose first
iteration surely runs gets, in the scoped flow only, a copy of its head blocks (the condition's evaluation) for the
entry, whose way past the body is removed: the zero-iteration path is gone, later iterations keep their exit. A
position in a copied block stands for the copy's too (a read in the condition sees the writes before the loop and the
body's). A condition decided for every iteration (the scope at the condition's own node, which PHPStan merges over the
iterations: `while (true)`, `while (false)`, `do … while (false)`) removes its edges everywhere. The consumer case:
`$total = 0; foreach ([1, 2] as $v) { $total = $v; } echo $total;` reaches only the loop's write.

**What the feeder feeds** (`ScopeFeed::feed()`, public PHPStan API only): at a condition's own expression node (the
scope PHPStan evaluates it in: an `elseif` after the earlier conditions failed, a `match` arm after the earlier arms),
its boolean value; at a `While_` (and a `For_` without initialisation) its first iteration; at a `foreach`'s iterated
expression its emptiness. Every condition reached is fed, decided or not, so a disagreement (the same body analysed in
two contexts, one deciding, one not) joins to POSSIBLE. A consumer's existing walk provides it by handing every node of
the body (a rule or collector on `Node`); one handing only calls (phpstan-spaghetti today) still feeds the conditions
that are calls (`if (is_file($f))`).

**The PHPDoc rule.** PHPStan's constant-condition rules read a condition through `ConstantConditionRuleHelper`:
`getType()->toBoolean()` with `treatPhpDocTypesAsCertain` and `getNativeType()->toBoolean()` without, the tip "Because
the type is coming from a PHPDoc" marking a decision the native type does not make. The feed records both
(`feedCondition($cond, $value, $native)`, `feedLoop()` likewise): the native decision is the CERTAIN one, used by
`ScopeFacts::flow()`; a decision only PHPDoc types make is POSSIBLE there (its arm may run) and used by
`flow(true)`, PHPStan's own `treatPhpDocTypesAsCertain` notion. `conditionAt($cond, $phpDoc)` and `loopAt()` answer
either. A function's result is native only by its declared return type: `is_string($s)` of a `@param string $s` and
even `is_int($i)` of a native `int $i` are PHPDoc-decided (the type-specifying extensions are not native). Tested both
ways (`deadArms.php`: `phpDocOnly()` keeps both writes natively and only the arm's with PHPDoc; `elseIfAlwaysTrue()`
with `$i <= 0` after `$i > 0` failed removes the `else` natively).

**Tests.** `ScopeFeedTest` through PHPStan's `RuleTestCase` and the probe rule over `Fixtures/ScopeFeed/deadArms.php`
(`if (false)`, `if (true) … else`, an always-true `elseif`, PHPDoc only, ternary and short circuits, `??` on a never-null
and a nullable left side, `instanceof`, `foreach` over `[1, 2]` and `[]`, `while` first iteration, `for (; true;)`) and
`deadArms80.php` (`match`, `switch`), each with the exact reaching set at the syntax tier, the scope tier and (where it
differs) with PHPDoc. `ScopeFactsTest`: a loop that surely runs (the read in its condition reaches the writes before the
loop and the body's), a `never` call in a dead arm, write-backs fed in either order. `ControlFlowDifferentialTest::
testTheScopeTierHoldsOnEveryRunWhereLiteralsDecide`: `GeneratedBodies` with literals (`if (true)`, `false && …`, `match
(1)`, `switch (2)`, `while (false)`, `do … while (false)`, `foreach ([1, 2] …)`, `foreach ([] …)`, `$f = true; while ($f
|| …) { $f = false; … }`), the decisions PHPStan makes of them fed, every body run for all 256 inputs. Seed 20261130:
300 bodies, 76,800 runs, 15,832 checks, 1,270 decisions fed, **0 differences**; reaching sets with a write never
observed 557 at the syntax tier, 209 at the scope tier; the syntax tier's 5,204 answers identical before and after
feeding. Seeds 1–5 (1,000 bodies each) and 6 (1,500): 0 differences, imprecise sets 2,071 → 702, 2,162 → 719, 2,064 →
701, 2,020 → 709, 2,183 → 741, 3,006 → 1,017; syntax answers unchanged (19,884 to 29,930 per seed). It bites: the
outcomes swapped gives 65,424 differences, the copy keeping the zero-iteration exit while dropping the body 4,692; the
aliasing of copied positions is pinned by the `ScopeFactsTest` loop (the differential's markers are never in a loop's
condition).

**Validated against the consumers** (scratch, nothing committed):

- phpstan-spaghetti `b85090b`, its collector made to feed every top-level node (not only calls): `Overwrites/loop.php`'s
  two tier differences of its step 3 (`$total` at the return and at the end: `$total = 0` and the loop's write) are
  exact, the loop's write only, as the old markers had it. The only other change over its fixtures:
  `ThrowExpression/throws.php` lines 19 and 25, `$input ?? throw …` after line 7's `$input ?? throw` made `$input`
  non-null: the right side is dead, so the throw's stopping point has no reaching write at all (PHPStan's walk still
  visits it); its `HeaderOutputCaughtRuleTest` would lose "written here" there. A consumer meeting an empty set at a
  stop PHPStan reaches knows the core proved it unreachable. Unchanged (it feeds calls only), its `tests/Unit`
  (1,948 tests, `Seam` 175 and `Rule` 46 among them) pass over the new `src`.
- phpstan-nette `c946a303` (`ReadPoint` already a selection over the core's effects), the last rounds' comparison inside
  a PHPStan walk of its fixtures with steps 4 and 5 fed by `ScopeFeed` (1,398 files, 3,402 bodies, 65,402
  `changedBetween()` questions between top-level statements up to three apart, 2,741 `writesOf()` writes): `ReadPoint`
  differs from the syntax tier in 1,420 answers and from the scope tier in 420 (the same 420 with PHPDoc). Step 4 makes
  1,001 exact (by-value arguments) and changes 7 more (a `never` call ending a path, a by-value argument beside
  another effect); **step 5 changes no
  answer here**: 56 native (80 PHPDoc) decisions in 55 bodies, none between two of the statements asked, and no
  `writesOf()` write in a dead arm. The remaining 420:

| Class | Count | Example | Why |
|---|---:|---|---|
| a by-reference may-write the scope tier cannot resolve | 275 | `QueryBuilding.php:34-36 $qb` | 174 every call between unresolved in the fixtures, 76 beside resolved ones, 25 PHP may write (`MLocalNameSets.php` `$typed`) |
| `ReadPoint` changed, no variable effect between | 111 | `FormBuilding.php:55-58 $input` (`$form->removeComponent()`), `Offset.php:196-198` (`unset($form['a'])`), `ParityForms.php:222-223 $warned` | domain events (identity, step 6) and `ReadPoint`'s conservative closure-capture rule |
| `ReadPoint` changed by a write on a path that leaves | 17 | `ParityForms.php:446-462 $e` (the catch returns) | `ReadPoint` is flow-insensitive between two points |
| the core changed, `ReadPoint` not | 17 | `ParityForms.php:157-162 $row` (a write between), `ReplicatorRowKeys.php:18-24 $row` (a foreach) | `ReadPoint`'s own exclusions (nette's rulings) |

  The profiling application (`generate.php … 30 50 15 30 300`, `buildWorkers: 1`, `maximumNumberOfProcesses: 1`) with
  the core of `e437364` and of this round overlaid on scratch copies of phpstan-nette `c946a303`: first and cold run
  (`--debug`) `029a3b6708dddf02849694fe01f3cac0` both, prime and warm run `99709ed1a20cb1dfef68b3630dd563c0` both (paths
  normalised).

**Changed public signatures and behaviour** (step 5 and the requests):

- `ScopeFacts::feedCondition(Expr $condition, ?bool $value, bool $native = true)` (was `bool $value`; null: undecided);
  `knowsCondition()` now only for the conditions listed above (was any node the body evaluates); `conditionAt($cond,
  bool $phpDocTypesAsCertain = false)`; `flow(bool $phpDocTypesAsCertain = false)`; added `knowsLoop()`, `feedLoop()`,
  `loopAt()`, `feedWriteBack()`, `complete()`, `isComplete()`.
- Behaviour of `ScopeFacts::flow()`: fed conditions and loops now remove ways; a by-reference argument defines its
  variable. `ScopeFeed::feed()` feeds conditions at their expression nodes (was at the `If_`/`ElseIf_`/`While_`/`For_`/
  `Ternary` statement nodes) and every condition reached (was only decided ones), loops, write-backs, completion.
- `ArgumentScope::__construct($read, $write, $outType, ?string $passing = null, ?string $outTypeSource = null, bool
  $writtenBack = false)` (the passing derived from the tiers when null); added `getPassing()`, `isByReference()`,
  `getOutTypeSource()`, `isWrittenBack()`, the constants; `key()` and so `ScopeFacts::digest()` include them.
- `ControlFlow`: added `reachingWritesAtExit()`, `reachingWritesAtStop()`, `runs()`; with `$throughs` the only base write
  is CERTAIN (was POSSIBLE); `__construct(…, array $neverCalls = [], array $scope = [])`; the `$flow` array holds
  `conditions` and `loops` (built by the core only).
- `StoppingPoint::__construct($kind, $node, $caught, $runs, array $positions = [])`.
- Service `orisai.trace.scopeFeed` autowired.
- Internal: `VariableEffects::conditionOf()`, `decidesLoop()`, `scopedFlow(…, array $scope = [])`,
  `VariableEffectsBuilder::CONDITION_*`, `CallScope::withWrittenBack()`, `ArgumentScope::withWrittenBack()`,
  `StoppingPoint::getPositions()`, `Facts\WriteBackAdapter`.

**What remains for steps 6 and later.** The composer does not read the scope tier yet (step 5's composer half: `Arm`
runs before `condition()`, loop conditions per iteration, nested `throw`/`exit` as jumps, assignments in any expression,
the catch variable bound; it needs the decision 6.4 "which bodies get a scope pass"). A `for` with an initialisation has
no first-iteration decision (no public scope after the initialisation). `??=`, nullsafe short-circuits and `assert()`
are not decided. Identity (step 6) owns the 111 `ReadPoint` changes without a variable effect (`removeComponent()`,
`unset($form['a'])`).

### Step 6, the core side: object identity (2026-11-30)

**The consumers' requests first** (each general API with per-construct tests; `SelectionDifferentialTest` and
`ControlFlowDifferentialTest` unchanged at 0 differences, the existing answers unchanged):

| Request | Answer |
|---|---|
| A1. the statements holding a node | `VariableEffects::structure()` (`Facts\Structure`, recorded by the effects pass itself: no walk of its own): `chainOf($node)` the `StatementPosition`s from the body to the node, outermost first (owner: the body, a statement, or the part holding the list: `ElseIf_`, `Else_`, `Case_`, `Catch_`, `Finally_`; the owner's sub-node; the index), `isEarlierSibling($statement, $node)` (in a list on the node's way, before the statement there holding it; one nested in an earlier statement is not: `ReadPoint::ranBefore()`'s structural rule), `loopAround()`, `tryAround()` (the next position on the chain says try, catch or finally), `closureAround($node)` (the closure or arrow function the body declares whose span holds a node of another body, one level), `knows()`. `foreach ($xs as $x) { if ($c) { $form['a']; } }` → `Function_.stmts[0] Foreach_.stmts[0] If_.stmts[0]` (`StructureTest`). |
| A2. closures of constant expressions | `declarations()` lists them, never walked as code: a class's attributes, its members' attributes, property defaults, class constants and enum cases are declarations of the body declaring the class (with the class); a function-like's parameters' defaults and attributes are the function-like's own (they run when it is called); the attributes of a function, closure or arrow function the body declares are the body's. `Declaration::getConstantExpression()` says where (`IN_PARAMETER`, `IN_ATTRIBUTE`, `IN_PROPERTY`, `IN_CLASS_CONSTANT`, `IN_ENUM_CASE`), null for any other declaration. A global `const X = static fn () => 1;` was already walked (a closure of the top level). PHP-Parser 5 parses them on every profile, so the fixture needs no gate (`ConstantExpressionClosureTest`, also on PHP 7.4). |
| A3. a per-body scope pass | Below, "The scope pass". |

**The identity facts.** `VariableEffects::objects(?Assumptions)` (syntax tier) and `ScopeFacts::objects(?Assumptions,
bool $phpDocTypesAsCertain)` (scope tier: over the scoped flow, with what was fed of each call and clone as the
defaults) give `Facts\ObjectFacts`: one forward pass over the body's control flow (`Facts\ObjectFlow`, internal) to a
fixpoint, then a last pass recording the state before every position and the events; every query is a lookup
(`ObjectFactsTest::testOneBuildAnswersEveryQueryWithoutVisitingSyntax`: one build, more than 100 queries,
`ObjectFlow::visits()` and the effects builder's visits unchanged). The state per path: the objects each variable may
hold (a set; `-` no object or undefined), the elements of the array a variable holds when known (literal keys, `*` the
others), the fields of objects (unlisted: unknown), the escaped objects with a tier, reference groups, variables bound
outside, closures' by-reference captures. Memoised per assumptions object (and per digest at the scope tier).

| Construct | Identity |
|---|---|
| `new C` | a new object `NEW` of the site; when the site runs again (a loop) the earlier one becomes the site's summary (`*`, never one object): `foreach (…) { $o = new O(); if ($x) { $keep = $o; } }` → `$o` the site, `$keep` the site or its summary |
| `$this`, a parameter, a closure's captured variable | objects from outside (`THIS`, `PARAMETER`, `CAPTURED`), escaped from the start; they stand for the value whatever it is (it may be no object) |
| `$b = $a` | the same set: must-alias while neither is rewritten; branches join to the union, CERTAIN only for the one object held on every path |
| a call's result | of unknown identity (`RESULT`, escaped) unless its `CallEffect` says: the receiver, argument N, a new object (`FRESH_RESULT`), a copy of the receiver (`COPY`), a copy or the receiver, a child the receiver holds (`CHILD`, with the domain's `CallPayload`), no object |
| `$a = &$b`, `foreach (… as &$v)`, `$a = &$o->p` | one group: a write of either is a write of both (strong when the group is certain); bound to a field, a write of the variable writes the field; bound elsewhere, the variable is bound outside |
| `global $g`, `static $s`, a by-reference parameter, `use (&$x)` inside the closure | bound outside: an object read from outside (`OPAQUE`), rebound (a new `OPAQUE`) by every call that may run unknown code |
| `use ($x)` / an arrow function's capture | the closure (`CLOSURE`, a new object) holds the captured objects as fields (`use:x`) and `$this` unless static: the same objects; it escapes them when it escapes |
| `use (&$x)` in the creating body | only a call that runs the closure (`$f()`, a callable argument the `CallEffect` runs now, by default any) rebinds `$x`; once the closure escapes (stored outside, handed to a call keeping it) every later unknown call may (`testClosureCapturesByValueAndByReference`). The control flow's step-3 default ("bound by reference: POSSIBLE everywhere") is unchanged in `flow()`, refined here only |
| `$o->p = $v` | a WRITE event of every object `$o` may hold (CERTAIN when it holds one object on every path); the field strongly updated when `$o` certainly holds one non-summary object, else united; a dynamic name or a deeper place leaves the field unknown and escapes the value; the value escapes with the holder |
| `$arr['k'] = $v`, `$arr[] = $v` | on an array: its element (strong for a literal key; `*` otherwise); on an object: its `offsetSet()`, a POSSIBLE modification, the object and the value escape, unknown code runs |
| `$x = $o->p` / `$arr['k']` | what the field or element holds; an unknown one is an object from outside (`OPAQUE`), the same on the next read (materialised) until something may change it |
| arrays | `$b = $arr` copies the elements: the same objects; `[...$arr]` the elements under `*`; `[$a, $b] = [$x, $y]` by position or key; a nested array or an array stored into a field escapes its objects (a read back from a structure the facts do not follow is an object of unknown identity, which may be any escaped one) |
| a method call | a CALL event of the receiver's objects with the `CallEffect`'s receiver tier (default POSSIBLE, NEVER for a pure method), its fields unknown after a possible modification; the receiver escapes when the call may run unknown code (it has `$this`); `parent::m()`, `self::m()`, `static::m()` call on `$this`; `$f()` of a closure runs it, of an object is its `__invoke()` |
| an argument | an ARGUMENT event with the parameter's tier (default POSSIBLE), escaped unless the call is pure; a closure argument runs now (default) or later (escaped) per the `CallEffect` |
| a call running unknown code (default) | every escaped object an UNKNOWN_CODE event (POSSIBLE modification, its fields unknown), every variable bound outside rebound |
| `return $o`, `throw $e`, `yield $o` | RETURN event, escaped |
| `catch (E $e)`, `foreach ($unknown as $v)`, an iterator | an object from outside (`CAUGHT`, `ITERATED`; iterating an object is a POSSIBLE CALL of it and runs unknown code) |
| `include`, `eval`, `extract()` | unknown code; the variables they may write hold an object from outside |
| `goto` | the facts are open: every place may hold anything, every alias is possible |

Queries (`Node|Point` for a position, a variable's name or a `Place` on a named variable for a place):
`identitiesAt($place, $at)` (`HeldObjects`: each object with its tier, `mayHoldOther()`, `single()`),
`mustAlias()`, `mayAlias()` (two objects may be one when both have escaped and one is from outside; a fresh object not
escaped is no other), `eventsOf($object)` (of the object and its site's summary), `modificationsOf($object, $from,
$to)`, `modifiedBetween($place, $from, $to)` (`ObjectChange`: the objects at both points, `getSame()` — CERTAIN only
when the place holds the one object at both and its site does not run again between, NEVER when it certainly holds
another —, `getModified()` — CERTAIN when every path between modifies it, NEVER when none can —, the events),
`escapes($object, $before)`, `discardedCopies()` (a call returning a copy of a receiver it does not modify, as a
statement: `$url->withHost('x');`; the reason's detail `copy` or `copyOrReceiver`; a fact, not reported by the core),
`objects()`, `isOpen()`.

**`CallEffect` and `CallEffects`.** `Facts\CallEffect` (immutable): the receiver's modification tier, each argument's
(and the others'), the result (`RETURNS_*`), a child the receiver holds (`creatingChild(CallPayload)`: the domain's
payload, keyed into the digest), each callable argument run now, later or never, whether unknown code may run, whether
the call terminates (it ends the path in the identity facts only: the flow is unchanged), for a clone the fields its
`__clone()` replaces (`cloned([])` shallow, `cloned(['c'])`, `cloned(null)` unknown); `unknown()` the default, `pure()`,
`join()` for two feeds. It travels in the existing `Assumptions`: `withCall($node, $effect)` per call, `new` or clone,
`withCallEffects($body, CallEffects $source)` asks a domain's `Facts\CallEffects` (`effectOf(Call, VariableEffects)`,
`fingerprint()`) once per call of the body; `callEffectAt()`, `calls()`; the memoisation by object and `digest()` (now
including the call effects and the sources' fingerprints) are the assumptions' own. The write assumptions keep their
meaning and now also decide a by-reference argument's rebinding in the identity facts (NEVER: the call passes the
variable by value). The scope tier's defaults (`CallScope::getEffect()`, fed by `ScopeFeed`): a callee without side
effects (`hasSideEffects()->no()`: `@phpstan-pure`, PHPStan's pure functions; `@phpstan-impure` is not) is
`pure()`; a method of an immutable class (`ClassReflection::isImmutable()`: `@immutable`, `@readonly`,
`@psalm-immutable`; `isReadOnly()`: a readonly class) never modifies its receiver; a declared `$this` return (the
declaration's, `ThisType`: the call's own return type has it resolved) returns the receiver; a pure or immutable
method declared to return `static` or its own class returns a copy or the receiver; `unserialize()` returns new
objects. A clone of objects whose classes have no `__clone()` (every class of the type, `hasNativeMethod()`) is
`cloned([])` (`ScopeFacts::feedClone()`/`cloneAt()`). Since 2026-12-04 also the side effects PHPStan lists of a callee
(`getSideEffects()`, see below), reason `sideEffects`.

### PHPStan's listed side effects as call defaults (2026-12-04)

PHPStan 2.4.0's `@api` `SideEffects` (`FunctionReflection`/`ExtendedMethodReflection::getSideEffects()`) refines the
scope tier's default `CallEffect` (`ScopeFeed::listedEffect()`), read from PHPStan's sources:
- **Where a list exists.** `SideEffectsFactory::createFromReflection()` builds it from `resources/functionMetadata.php`
  (built-in functions and methods, read for methods by `PhpClassReflectionExtension`). Anything else (user code, a
  union or intersection receiver's method, an annotation or dummy method) gets no named effects and `others` =
  `hasSideEffects()`: `@phpstan-pure` (No: already `pure()`), `@phpstan-impure` or a `void` return (Yes), else Maybe;
  only the pure-unless flags add called and written parameters. So a user method answers nothing new:
  `$logger->log($x)` stays a possible modification of `$logger` and `$x`, whatever its body. `@param-out` and
  by-reference parameters are written only where a list exists; a method without a body (abstract, interface) is
  overridable (below).
- **A callee the call binds.** A subclass may override a method with more effects, so only a callee no other code can
  replace is read: a function; the constructor of a named class (`new static` is not); a static call of a named class
  (`static::` is not); a private or `final` method; a method whose receiver's classes are all final by keyword, enums
  or anonymous. `projectType` does not widen it: in an `open` project the overriding subclass may be a caller's, and
  in a `closed` one it is analysed code the feed does not look up (a hierarchy check is a possible follow-up).
- **Callables are not the callee's.** PHPStan's list leaves out what a callable it is handed does ("a call only knows
  its own effects"), and a callback such as `usort()`'s is not even a called parameter. A callee with a called
  parameter or a parameter declared `callable` (null removed) is not refined.
- **No object touched.** A list of only output and other I/O, reads of global state, time and randomness, sleeping,
  warnings, and the named parts of global state that hold no objects (errors, stat cache, mbstring, the random
  generator) (`hasOnly()` yes) is `pure()` with reason `sideEffects`: no argument or receiver modified, no unknown code
  run. `exit` and `writes-global.session` (a session handler runs) are not among them.
- **Otherwise** the receiver is NEVER modified without `writes-this`, an argument NEVER without a write of its
  parameter (`writesParameter()` no); unknown code still runs, so the objects it may reach stay possibly modified
  through it.
- A dynamic side-effects extension may answer a call more widely than the declaration; their registry is internal and
  not asked.
- A consumer's `Assumptions`/`CallEffects` still win (`ObjectFlow::effectOf()`).

What it changes: [side-effects-differential.md](side-effects-differential.md).

**Overridable methods in a `closed` project: not built, the source is missing** (2026-12-05). In a `closed` project
(`Support\PackageType::PROJECT`) every override of a project class is analysed code, so a call on a non-final class
could be refined by PHPStan's `getSideEffects()` when every implementation agrees. Sound only with every override
known; none of what the core or the consumers hold enumerates them cheaply:
- PHPStan's `ReflectionProvider` answers a class by name, never the classes extending it.
- The core's stores are per file or per body: `Support\TokenFactsStore` keeps the class-likes a file declares (names,
  whether a class) and the names it mentions, not what each extends, implements or uses (`ClassLikeDeclarations`
  skips anonymous classes); `PhpstanConfigSalt` walks the configured paths only to find mentions of configured
  symbols; `ProjectPaths` is the list of paths; the summaries (`Summary\MethodSummaries`) are per method asked; the
  scope walk and the facts are per body. The composer's `TraceHooks::mayOverride()` is a domain's yes/no by finality.
- The consumers: phpstan-nette's Latte discovery (`PreAnalysisIndexBuilder::universe()`) lists the class names of the
  configured paths minus `excludePaths` per run, without their parents, and is not handed to the core;
  phpstan-spaghetti has no class index.

What a sound refinement needs, each a new whole-project piece: (1) a pre-analysis index of every class-like of the
configured paths with its parent, interfaces and used traits (token-based from the cached tokens, or reflected per class
on a cold run as phpstan-nette's discovery does) and the methods each declares; (2) its completeness rules: anonymous
classes (`new class extends A`), `class_alias()`, `eval`, conditional declarations and `__call()` keep a method open;
test code inside the paths counts (a closed project's test doubles override too); a vendor receiver is never refined
(vendor subclasses are not analysed); (3) the dependency: an answer refined by "no override disagrees" depends on every
file of the project (a new subclass anywhere changes it), which PHPStan's per-file dependencies cannot express, so the
index's digest must salt the scope tier's stores and invalidate PHPStan's result cache for the callers (a result-cache
meta extension, as phpstan-nette's discovery index does), i.e. any added or changed class re-analyses every refined
caller. Per the task's limit it is not built; moving phpstan-nette's discovery universe into the core with the parents
recorded is the cheapest start.

Built 2026-12-06 as a token index of its own, not from phpstan-nette's discovery universe: [class-hierarchy.md](class-hierarchy.md)
(per-class value dependencies instead of a whole-project salt; test doubles counted by default, `countTestDoubles`).

**Cloning, each way** (`ObjectFactsTest`, `ScopeFeedTest::testPhpstanKnowsWithersFluentSettersAndClonesWithoutCloneMethods`):

| Variant | Decided where | Facts |
|---|---|---|
| `clone $o` | the core | a new object `CLONE` of the site, `getSources()` the originals; its fields copied: the same children; a CLONED event of the original (no modification); later writes of either do not reach the other |
| `__clone()` | syntax tier: unknown, so every copied field may be replaced (the same child POSSIBLE) and unknown code runs; scope tier: no `__clone()` → exact share; a first-party `__clone()` body or a vendor one: a `CallEffect::cloned([...])` given with the assumptions (the core reads no other body: the composer or a dependent reads that body's own facts and states the fields it replaces) | `cloned(['c'])`: the copy's `c` a new object |
| PHP 8.5 `clone($o, ['p' => $v])` | the core (a `FuncCall` named `clone`; PHP-Parser 5 on every profile) | a new `CLONE` with the fields copied and `p` replaced on the copy by `$v`; the original keeps its own; a non-literal key or a non-array leaves the copy's fields unknown |
| a wither (`$b = $a->withX(1)`) | a `CallEffect` (`RETURNS_COPY`, receiver NEVER); scope tier: immutable or pure and declared `static`/its class → copy or receiver (POSSIBLE both) | `$b` a `COPY` with the receiver's fields, each possibly changed; the receiver's CALL event NEVER |
| a discarded wither (`$a->withX(1);`) | as above | `discardedCopies()` |
| the mutable twin (a setter returning `$this`) | `CallEffect` (receiver CERTAIN, `RETURNS_RECEIVER`); scope tier: a declared `$this` return | must-alias with the receiver, a CALL event (CERTAIN with the effect, POSSIBLE by default) |
| engine copies | the core | `$b = $arr` and `[...$arr]` share the objects; a by-value capture shares the object; `unserialize(serialize($o))` new objects at the scope tier (`unserialize`'s default), an object of unknown identity otherwise; `iterator_to_array()` and other calls: an array of unknown elements (objects from outside) |

**Differential check** (`ObjectDifferentialTest`): bodies generated from a seed (`new O(site)`, `$x = $y`, `clone`,
`$x->p = $y`, `$x = $y->p ?? $z`, `if ($in[k])`, `foreach ($in[k] ? [1, 2] : [] …)`, markers `at0(N, $a, $b, $c,
$d)`), each run for every input of 6 bits; at each marker the objects each variable and its two properties hold
(`spl_object_id`, the creating site, whether the latest of it; clones mark their own) are checked against
`identitiesAt()` (a certain object must be the one held, a held object of a site must be in the set unless it may hold
another), `mustAlias()`/`mayAlias()` per pair, and between consecutive markers of a run `modifiedBetween()` (CERTAIN
same / NEVER same against the object identity, NEVER modified against the object's properties). Two configurations
per body: the markers and constructors pure with clones known shallow (the domain's assumptions), and every call of
unknown effect. Seed 20261130: 120 bodies, 7,680 runs, 2,178,048 checks, 180,816 certain answers, **0 differences**;
seeds 1, 2, 3 with 150 bodies each: 0 differences (2.70–2.77 M checks each). It bites: a clone taken for the original
6,288 differences, no summaries for a site that runs again 2,376, every field update strong 440, a property write not
a modification 6,352. While being written it found three unsound answers, fixed before landing: a field missing on one
path joined as known (`$b->p = $b` in one arm), a site that ran again between two points taken as the same object, and
the markers' by-reference may-writes (the write assumptions now reach the identity facts).

**The scope pass** (A3). `Facts\ScopePass` (service `orisai.trace.scopePass`, autowired) gives the owner-approved
two-phase guarantee as a service: `run(VariableEffects $facts, ScopeWalk $walk)` feeds every node a whole walk of the
body hands (through the one `ScopeFeed`), the closures and arrow functions the body declares from the same walk (each
node to the facts of the innermost function-like holding it), and completes them all; a body already complete is
skipped, a walk that fails completes nothing. `Facts\ScopeWalk::walk(callable $visit)` is the caller's: its own
analysis replayed, or a NodeScopeResolver pass. `ScopeFacts::isComplete()` is true exactly when a whole-body pass fed
it (the pass, or `ScopeFeed` at PHPStan's return statements node of the body). Feeding is a join, so the answers after
a pass are independent of what was fed before it and in what order (`ScopePassTest`: PHPStan's walk recorded and
replayed in its order and reversed over fresh facts gives one digest and one answer; the closure is completed too).
The pass that obtains a walk itself was not moved here this round, because it cannot be done without changing
phpstan-nette's behaviour:

- PHPStan has no public way to get the scope at every node of a body it is not analysing: phpstan-nette's
  `Latte\Bridge\Tracing\ScopeValueTyper::compute()` calls the internal `NodeScopeResolver::processStmtNodesInternal()`
  (and `processFileNodes()` for a script) with `ScopeFactory::create(ScopeContext::create($file))`, `enterNamespace()`,
  `enterClass()`/`enterTrait()`, the internal `MutatingScope::toWalkScope()`, `pushExpressionResultStorage()` with an
  `ExpressionResultStorage`, `NodeScopeResolver::suspendNodeGatherers()`/`restoreNodeGatherers()` and
  `StatementContext::createTopLevel()`; a trait method is renamed as the using class adapts it (`asUsed()`); the
  dependencies come back through `DependencyResolver::resolveFileDependencies()` (phpstan-nette's
  `docs/internals/phpstan-workarounds.md`, "Template values typed by a per-body scope").
- The move (**done 2026-12-05**, [below](#the-scope-pass-moved-for-the-template-value-typer-2026-12-05)): one internal adapter here, `Facts\NodeScopeWalk implements ScopeWalk` (the only user of those internals,
  `phpstanApi.*` ignored there with the reason, as `WriteBackAdapter` is for `VariableAssignNode`), constructed with
  `NodeScopeResolver`, `ScopeFactory`, `ReflectionProvider` and the body (file, class or trait and using class), whose
  `walk()` is `compute()`'s scope part; a service `orisai.trace.scopePasses` keeping one pass per body node, keyed by
  the node (an attribute, released with the AST, as the facts) and by the class context (a trait method per using
  class), invalidated with the AST; a pass whose walk was cut by an open question (a cycle through the body being
  typed) is provisional: its facts are not marked complete and not kept beyond the generation, by the rules of
  the core's `Support\OpenQuestions` (`computing('scope pass')`, provisional answers within a generation, taint); its
  answers enter a store only with `ScopeFacts::digest()` and `isComplete()` in the key.
- Checklist for moving `ScopeValueTyper` onto it (corrected 2026-12-04 from the consumer's review):
  1. **Done 2026-12-05.** `compute()`'s walk becomes `NodeScopeWalk::walk()`, its callback collecting the expression types besides the
     `ScopePass` feeding (one walk serves both).
  2. **Done 2026-12-05.** **The walk's dependencies come back.** `ScopeWalk::walk(callable $visit): ?array` returns the files the walk
     depended on besides the body's own (what `processFileNodes()`/`processStmtNodes()` return, resolved to paths by
     the walk: `DependencyResolver::resolveFileDependencies()` stays inside the adapter), null when it did not walk the
     whole body; `ScopePass::run($facts, $walk, ?string $context = null): ?array` returns them (accumulated per body
     over the contexts, `ScopeFacts::dependencies()`; a skipped pass returns the stored ones), so the consumer keeps
     using them as the file's dependencies for the result cache.
  3. **Done 2026-12-04 (the facts), 2026-12-05 (the walk renames as the using class adapts).** **Trait methods.** PHPStan analyses a trait method as a shallow `clone` of its `ClassMethod` per using class; the
     statements are shared objects. `VariableEffects::of()` maps a clone to the facts of the node they were built for
     (by the shared statements: `VariableEffects::sameBody()`, an attribute on the first statement), and `ScopeFeed`
     ends the body at the clone's `MethodReturnStatementsNode`. The facts of one trait method are fed from every
     using class: two contexts joined order-independently (feeding is a join), each completed on its own
     (`ScopeFacts::complete(?string $context)`, `isComplete(?string $context)`, `completedContexts()`: the using
     class's name, `''` for a body's own; `ScopeFeed` completes with `Scope::isInTrait()`'s class). A pass runs once
     per context (`run(…, $context)`). `TraitContextsTest`: a trait used by two classes whose `make($x)` passes by value
     in one and by reference with `@param-out` in the other: in either order one set of facts, `$x` CERTAIN from the
     first context alone, the join (both writes POSSIBLE) after the second, one digest.
  4. **Done.** **Whose is what (doc fix).** The value dependency collector (`ValueDependencyCollector::startFile()`/
     `finishFile()`) is PHPStan's, wrapped around the walk by the caller in phpstan-nette; `OpenQuestions` lives in
     this core (`Support\OpenQuestions`, `computing('scope pass')`).
  5. **Counted 2026-12-05.** **Cost.** A whole-body pass feeds every node of the walk: one `ScopeFeed::feed()` per node PHPStan visits, counted
     by `ScopePass::fed()` (test-only static counter beside `passes()`): the 11-line fixture `pass.php` (a condition, a
     closure, an echo) is 40 nodes. A body's pass costs about as much as PHPStan's own walk of it plus a constant per
     node; the 108 passes of the profiling application are counted by `passes()`/`fed()` when moved.
  6. **Held 2026-12-05** (the typer and the read point walk the nodes of `orisai.trace.sharedRichParser`, the analysed files' own AST, and ask with them). **"Released with the AST"** holds only for ASTs whose nodes stay alive as long as their use: the facts and the
     scope tier are attributes of the body node (and of its first statement), so an AST the consumer parses itself
     (a compiled template, a per-include-context clone) must keep the node objects the facts were built on for as long
     as it asks (asking with a re-parsed or deep-cloned node builds new facts and feeds nothing into the old), must not
     share one parsed node between two different sources (an attribute would carry one file's facts to another), and
     must feed and ask with the same node objects it walks (a deep clone per include context is a body of its own; a
     shallow clone sharing the statements is the same body, as a trait method).
  7. **Done 2026-12-05 for phpstan-nette** (no format change: the typer's answers are byte-identical); phpstan-spaghetti not moved. The disk cache (`LatteAnalysisCache`, `codeVersion()`, `PhpstanConfigSalt`) stays, adding the core's facts
     version; the profiling application's first, cold and warm output md5 unchanged, the forms and Latte suites
     unchanged; phpstan-spaghetti's walk becomes a `ScopeWalk` over its own `processFileNodes()` per context (the
     context is the caller's), feeding the top level and completing it (`ScopeFeed::completeFile()`).

**The composer's two unsound behaviours, fixed** (step 7's core change for the composer's own model, not rewritten):
a clone is an allocation of its own at the clone site (one per original's class, `Values::cloneOf()`), its fields
copied from the original's where the clone is assigned or returned (`Values::copied()`); PHP 8.5 `clone($o, [...])`
copies the fields but the named ones and stores the given values into the copy, the original keeping its own
(`Composer::cloneWith()`). Fixtures failing before: `ScopeReach::clonedIsItsOwnObject()` (was `originalHolds:@this,T`,
now `T`) and `CloneWith::theOriginalKeepsItsOwn()` (the copy was `@this,T` and the original `@this,T`, now `@this` and
`T`). A clone in another position (an argument, `$x = f(clone $o)`) is the new allocation without copied fields (the
domains' `value()` answers its fields). Field stores and reference groups still never replace (step 8).

**Dependents** (scratch copies, the installed core equal to `9a0c8a6`'s `src`, the new `src` and `extension.neon`
overlaid). phpstan-nette `df6d1752`: `tests/Unit/Component` 184 and `tests/Integration/Forms` 109 tests pass;
`tests/Unit/Forms` 643 tests, **one fixture moves** (`Forms/Component/Fixtures/DumpType/MLocalAliasesShareTheObject.php`,
`cloned()`): line 75 `dumpType($form)` `{kept: string, copy?: string}` → `{kept: string}` (**corrected**: the add on the
clone no longer reaches the original); line 76 `dumpType($clone)` `{kept?, copy?, …+unknown}` → `{…+unknown}` (**less
precise**: the clone is a new allocation the forms domain keeps no tree for, so it is open; still sound); line 78 after
`$form->addText('after')` `{kept?, copy?, after?, …+unknown}` → `{…+unknown}` (**corrected** for `after`, the add on the
original no longer reaches the clone; less precise for `kept` and `copy`). The fixture's comment ("an add through the
clone is possible on the original only") states the old model. The profiling application (`generate.php … 30 50 15 30
300`, one process, `buildWorkers: 1`, `maximumNumberOfProcesses: 1`) with the old and the new core: first and cold run
(`--debug`) `e162a2d03c451168d36a952176df7cf7` both, prime and warm `3acf5cc75f86430725c5a04f704d9bb6` both (paths
normalised): it has no clone. phpstan-spaghetti `645fb82`: `tests/Unit` 2,011 tests, 55,285 assertions, unchanged.

**Changed public signatures and behaviour** (no dependent needs a change but the fixture above):

- Added: `Facts\{Structure, StatementPosition, ObjectFacts, LocalObject, ObjectEvent, HeldObjects, ObjectChange,
  CallEffect, CallEffects, CallPayload, ScopePass, ScopeWalk}`, `VariableEffects::structure()`, `objects()`,
  `Declaration::IN_*`, `getConstantExpression()`, `Assumptions::withCall()`, `withCallEffects()`, `callEffectAt()`,
  `calls()`, `CallScope::getEffect()`, `ScopeFacts::feedClone()`, `cloneAt()`, `objects()`; service
  `orisai.trace.scopePass`.
- Signatures, compatible: `VariableEffects::__construct(…, array $flow, array $structure = [])`,
  `Declaration::__construct(…, ?int $phpVersionId, ?string $constantExpression = null)`,
  `CallScope::__construct(…, bool $disagreement = false, ?CallEffect $effect = null)`.
- Behaviour: `declarations()` lists the closures of constant expressions (none existed before PHP 8.5's code);
  `Assumptions::isEmpty()` is false with call effects only (the flow ignores those); `CallScope::key()` and so
  `ScopeFacts::digest()` include the call effect and the clones fed (a digest stored by a dependent changes once: the
  stores' keys of scope-tier answers, none persisted by the dependents today); the composer's clone (above).
- Internal: `Facts\ObjectFlow`, `ControlFlow::passes()`, `graph()`, `positionsBefore()`, `aliasesOf()`,
  `positionsOfEffect()`, `ObjectEvent::getPositions()`, `ObjectFacts::__construct()`, `Values::cloneOf()`, `copied()`.

**Where the study and the sketch were wrong.** "Fresh only where known: `new`, `clone`": a clone with an unknown
`__clone()` runs code the body cannot see, so at the syntax tier it is a call of unknown effect besides a new object.
"An unknown method is a possible modification": so is an offset write on an object (`offsetSet()`), and iterating one;
offset and property reads (`offsetGet()`, `__get()`) are taken as reads (a default). The sketch's `LocalObject` per
site is not enough in loops: a site's earlier objects are a summary of their own (recency), or `$keep = $o` before the
next `new` must-aliases. "A clone becomes exactly its own object" needs the copied fields as POSSIBLE at the syntax
tier (`__clone()` unknown). "Fields of `$this` kept per path" holds within a body: every unknown call may rebind them,
since `$this` is escaped from the start; a method call on `$this` of unknown effect does. The sketch's
`aliasesAt($point)` groups are `mustAlias()`/`mayAlias()` per pair (groups are not transitive under may-alias).

**What remains for steps 7–9.** The composer's model still keeps fields only of allocations and holders, unites field
stores and reference groups (B2, B3) and keeps no field of `$this` (B6): step 8 moves it onto these facts (strong
updates where `identitiesAt()` is single, `$this`'s fields per path). The component tree's `cloned()` copy ids and
the forms fixture above are the consumer side of step 7 (a clone holding copies of the children: `__clone()` of
Nette's `Container` deep-clones its components, which a model states as `cloned(null)` or its own payload). Step 9
(locals carrying shapes) needs `CallEffect::creatingChild()` models for the adds and `modifiedBetween()` in place of
`ReadPoint::holders()`/`aliasOf()`. Consumers not moved: `AttachmentTraceState`'s `exactOf()`, `ReadPoint`,
`VisibleAdds`, `ComponentAddExtractor::computeVariableOrigins()`, `TemplateEffects::init()`,
`RegistrationRecognizer::localAliases()`, receiver typing in `CallResolver`.

**Questions for the owner.**

1. Should a constructor be able to escape the object it builds? `$o = new A($x); $o->p = $y;` — the core takes a new
   object as unreachable from outside until it escapes; a constructor of unknown effect storing `$this` in a registry
   would make a later unknown call able to change `$o`. Proposal: keep (a constructor registering `$this` is rare; a
   domain model states it), or treat every unknown constructor like a method call on `$this` (escape), which makes
   most locals escaped in practice.
2. `$form['a']` on an object is `offsetGet()`, a method: under ruling 1 it is a possible modification. The core treats
   offset and property reads as reads (`offsetGet()`, `__get()`, hooks). Proposal: keep, a model saying otherwise
   where it matters.
3. A pure method declared to return `static` on a mutable class (`getSelf(): static`): copy or receiver, POSSIBLE both.
   Proposal: keep; the body (first-party) or a model decides.
4. The forms fixture's `cloned()`: the clone is now open (`{…+unknown}`) where it listed `kept?`/`copy?`. Proposal: the
   forms domain's clone model (a `CallEffect` for the clone node or its own `cloned()` hook) states the copied
   children, as Nette's `Container::__clone()` does (each component cloned).
5. Default `flow()` and `objects()` by PHPStan's `treatPhpDocTypesAsCertain`? Decided 2026-12-04 (owner-confirmed): yes,
   built — the feed's `treatPhpDocTypesAsCertain` argument ([design-rulings.md](design-rulings.md#the-coordinators-defaults-since-2026-11-30-owner-confirmed-2026-12-04)).

The owner confirmed every question of this section with the recommended answers on 2026-12-04.

## 6. Decisions for the owner

1. **Is a modification of a held object through a method call a core fact, with a domain model per method and an
   unknown method = possible modification?** Example: `$form->setDefaults($d); $form->getName(); $fluent->where('a')`.
   Today a domain decides per call in `boundaryCall()`, and anything unmodelled is opaque. *Recommendation: yes.* The
   core emits `ObjectEvent::MODIFIED` for a first-party body it reads, `MAY_MODIFY` for an unread call, `modifiesNothing`
   when PHPStan says pure (`@phpstan-pure`, `hasSideEffects()` no) or a `CallEffects` says so; a domain's model only
   says *how* (what child, what clause).
2. **Does the core carry non-object values (SQL strings)?** Example: `$sql = 'SELECT …'; if ($x) { $sql .= ' WHERE a = %i'; }`.
   *Recommendation: not as core semantics.* PHPStan's constant-string unions answer 95 % of the sites at one point; the
   core offers a value-lattice extension point per local (join, widen, the domain's abstract value) only when the
   query domain's experiment (110 cross-body builders) proves it, and the variable effects already say where a string
   local is written.
3. **Are tiers part of every fact?** Example: `reachingWrites('x', p)` certain vs possible decides spaghetti's
   "undefined" vs "possibly undefined". *Recommendation: yes*, on every effect, arm, stop, held object and event, with
   reasons; it is the only way a certain finding stays never wrong.
4. **When does a body get the scope tier?** Example: a first-party helper the trace enters in the pre-analysis build,
   before PHPStan analyses its file. *Recommendation: every first-party body, always, through one scope pass per body
   per process (the `ScopeValueTyper` precedent, 108 passes here) or a consumer's walk (spaghetti) — never "if a scope
   happens to exist"; vendor bodies syntax tier only.* The alternative (syntax tier only) keeps PHPStan's dead arms out
   of the trace.
5. **How much of spaghetti's include semantics moves into the core?** *Recommendation: the effects only* — what an
   include may read and write (the `IncludeAnswer` contract plus the facts), `_once` as a path fact; the graph,
   contexts, headers, `@var-out`/`@var-optional`, markers and path folding stay in spaghetti. Spaghetti does not adopt
   the composer.
6. **Strong updates and the traced object's own fields.** Example: `$o->f = $a; $o->f = $b; $o->f` and
   `$this->grid = new Grid(); $this->grid->addColumn()`. *Recommendation: strong update when one object on every path
   (must-alias certain); `$this`'s fields kept per path within a trace, with "a method entered from outside starts
   from no state" kept as the rule for public methods.* Answer change.
7. **Byte-identical or "at least as precise" per step?** *Recommendation: byte-identical for steps 1–4 and 6 (old
   definitions reproduced as selections), "at least as precise" with a differential report for 3b, 5, 7, 8, each
   reviewed by the owner on the listed examples before it lands.*
8. **Per-body effect summaries (callee modifies its argument) — in the facts or in the composer?** *Recommendation:
   in the composer, as today, keyed like answers and under `OpenQuestions`; facts stay intra-body so they need no
   cycles or budgets.*
9. **One first-party definition for all three packages?** Example: `excludePaths: [lib/old]`, `include 'lib/old/x.php'`:
   foreign in spaghetti, first-party in the core; a command-line path outside `paths`. *Recommendation: the core's
   `ProjectPaths` + `VendorBoundary` (realpaths) for both; spaghetti's "not analysed" finding stays its own rule.*
10. **Which wrong answers are fixed rather than reproduced?** Section 1 lists 40+ disagreements; some are conservative
    (only add findings, A15), some unsound (A2, A3, A4, F1, F8 can make a certain finding wrong). *Recommendation: fix
    the unsound ones in the same release as the facts land (3b), keep the conservative ones as named selections until
    each consumer moves.*

## Owner's decisions (2026-11-30)

The owner agreed with the proposal: "I agree with the proposal." The decisions of the section above stand as
recommended:

1. A method call on a held object is a core modification event; an unknown method is a possible modification, a method
   PHPStan knows to be pure modifies nothing.
2. The core does not carry non-object values (SQL strings) as core semantics; a value extension point is added only
   once the query experiment proves the need.
3. Every fact carries a tier.
4. phpstan-spaghetti takes the core's variable effects and keeps its include graph, contexts, headers and markers; it
   does not adopt the composer.
5. Steps 1–4 and 6 are byte-identical; steps 3b, 5, 7 and 8 are reviewed as "at least as precise".
6. The unsound answers found are fixed in their own step, not reproduced.

### Cloning, every way an object is copied

Added by the owner to the identity work (steps 6 and 7): "One thing I'd add is check of various clonning methods -
explicit clone, the "clone with" from PHP 8.5 and internal clonning of immutable objects like nette/http's Url and
PSR's request and response object and their with* methods".

The identity facts therefore cover, each with fixtures and the vendor source read per supported line:

- **Explicit `clone $o`**: a new object with copied fields; later modifications of either do not reach the other.
  `__clone()` runs on the copy: a deep-cloning `__clone()` (first-party, read; vendor, modelled) gives the copy its own
  children, a missing one shares the children by reference (the copy's field holds the SAME child object: an add to
  that child is visible through both parents).
- **`clone($o, ['prop' => $value])`** (PHP 8.5 clone-with): a new object whose named properties hold the given values;
  the original keeps its own. Today the core's `cloneWith()` stores the "with" properties into the ORIGINAL's fields:
  that is fixed with step 7. The fixtures run on the PHP 8.5 profile only; the sources still parse on 7.4.
- **Immutable "withers"**: a method that clones `$this`, changes the copy and returns it (`with*()` of PSR-7 messages,
  requests, responses and URIs; `Nette\Http\UrlImmutable::with*()`, `Nette\Http\Request::withUrl()`,
  `DateTimeImmutable::modify()`/`with*()`/`set*()`, readonly classes with clone-with). The receiver is NOT modified and
  the result is NOT the receiver: `$b = $a->withHost('x')` leaves `$a` as it was, and a discarded result
  (`$a->withHost('x');`) changes nothing. First-party withers are read from their bodies (`$c = clone $this; …
  return $c;`, `return clone($this, [...])`, `return new static(...)`); vendor ones come from PHPStan's knowledge where
  it has it (pure / immutable / `@phpstan-pure`, `@psalm-immutable`, a `static` return on an immutable class) and from
  body models otherwise. This is the counterpart of the existing "fluent `$this` return keeps the object" rule: a
  method returning `static` is the receiver only where its body returns `$this`, and a copy where it returns a clone.
- **Mutable twins**: `Nette\Http\Url` (mutable: `setHost()` returns `$this`) against `UrlImmutable`; a model must not
  confuse them.
- **Copies made by the engine or a library**: `unserialize(serialize($o))`, `array` copies holding objects (the array
  is copied, the objects are shared), `iterator_to_array`, spread into a new array, a by-value closure capture of an
  object (the handle is copied, the object is shared).

A discarded wither result is a provable mistake and a candidate for a finding of its own; whether a package reports it
is that package's decision.

### A terminating operation ends the path (2026-12-04)

The consumer's case: `clone $form` of `Nette\Forms\Container` always throws `NotImplementedException`, so nothing after
it runs; before, a terminating `CallEffect` reached only the identity facts and the composer ran a clone as a copy.
The mechanism is general: any operation a consumer can name (a call, `new`, a clone, PHP 8.5's `clone($o, [...])`, an
include, an eval).

- **The facts.** `CallEffect::terminating(?string $throws = null)` (with a class: the operation always throws it;
  without: it never returns), `getThrows()`; given per operation with `Assumptions::withCall($node, $effect)` (or a
  domain's `CallEffects` for calls). `VariableEffects::flow(?Assumptions)`, `ScopeFacts::flow(?bool, ?Assumptions)`
  and so `objects()` end the path at such an operation: a `StoppingPoint` of kind `throw` with `getThrown()` the class
  (`neverCall` without one), caught by a catch around it by the class's name as a syntax-tier throw is
  (`getCaught()`), the catches reachable from it, nothing after it in its statement list running on that path.
  A clone is now a position of the flow (an operation without an effect, no implicit throw: the ruling "implicit
  throws only at calls, includes and evals" holds; `ControlFlowDifferentialTest`, `SelectionDifferentialTest` and
  `ObjectDifferentialTest` unchanged at 0 differences). An operation in an arrow function's expression (no statement)
  is not cut. Without such assumptions `flow()` is the same object as before (`TerminatingOperationTest`).
- **The composer.** `Compose\TerminatingOperations` (implemented by a domain's `TraceHooks`):
  `throwsAt(Expr $operation, Frame, PathState): ?string` for the clones and includes of a statement (outside the
  function-likes it declares); a path where it answers a class leaves the statement by a throw of that class before
  the statement runs, a matching catch continuing (`SoundnessTest`, `ScopeReach::clonedThrows()`: `caught:T` and no
  `afterClone`; a catch of another class may take it or not). A call keeps `TraceHooks::terminates()`.
- **Dependents.** Nothing changes until they state such an effect: phpstan-nette's forms domain states the
  `Container` clone through `TerminatingOperations` (its forms `TraceHooks`) and, where it reads the facts, through
  `Assumptions::withCall()`.

### An exit is never caught (2026-12-05)

`CallEffect::terminating()` without a class stood for an exit as well as a throw of an unknown class, and
`VariableEffects::caught()` gave such a stopping point CERTAIN under `catch (Throwable)`. PHP runs no catch and no
`finally` on an exit: pinned by `ExitBehaviourTest` on the PHP running the tests (7.4 and 8.4 in CI; checked by hand on
7.4, 8.4 and 8.5), with `Fixtures/Exit/exit.php` (`exit`, `die`, a function and a closure that exit inside
`try { … } catch (Throwable $e) { … } finally { … }` in an outer `try … finally`: the output is the try's first line and
the shutdown function, nothing else).

- **`CallEffect::exiting()`**: the operation always ends the script. Its stopping point is of kind `exit`, `getCaught()`
  NEVER; its path goes to the body's exit only (`ControlFlow`: the operation's block loses its throw edge, so no
  catch and no `finally` is reached from it), and a block leading only to it throws as before its effect only (an
  exception after its last effect would be the operation's own): `try { $x = 2; stop(); } catch (Throwable $e) { echo
  $x; } finally { echo $x; } echo $x;` gives `$x = 1` before the try at each echo, CERTAIN, and the write `$x = 2`
  reaches the body's exit through the stop only (`TerminatingOperationTest`). `exits()` says it.
- **`terminating()` without a class keeps its meaning, made conservative**: it never returns, exiting or throwing an
  exception of any class, so a catch around it, even of `Throwable`, may take it: `getCaught()` POSSIBLE (was
  CERTAIN under `catch (Throwable)`), kind `neverCall`; its block keeps its throw edge into every catch, as before.
  `terminating($class)` is unchanged (a throw of the class, every catch reached through the block's edge, caught by
  name).
- The earlier statements of the try keep their throw positions (every effect position of a try may throw, the
  builder's model, "a statement may throw anywhere"): in `$x = 2; $y = $o->name; stop();` the write still reaches the
  `catch` through the read's position.
- The syntax tier's own `exit` is unchanged: a stopping point of kind `exit`, caught NEVER, its path to the exit; its
  block keeps the throw edge every block of a try has.
- The composer is unchanged: it ends a path at an `exit` (`Flow::EXIT`, no `finally` run) and at a call
  `TraceHooks::terminates()` answers or one declared `never` by a throw of an unknown class (a `catch (Throwable)`
  takes it), whether that call exits or throws.

### The catches a termination reaches, by class (2026-12-05)

phpstan-spaghetti's follow-up 25 (a catch that does not take what an always-throwing include throws) and phpstan-nette's
clone of a forms container (`catch (LogicException)` around `Nette\NotImplementedException`) need a termination of
several classes and catches decided by the class hierarchy. Built as a capability; no existing call changes its answers.

- **The statement.** `CallEffect::throwing(?array $classes = null, bool $orExit = false)`: the operation always throws an
  exception of one of the classes (null: any), or exits with `$orExit`; `exiting()` (above) is the exit alone. Read back
  with `getThrownClasses()` (null any, `[]` none), `mayExit()`, `exits()`, `decidesCatches()` (true for these two,
  false for `terminating()`); `getThrows()` is the one class when there is exactly one and no exit. Two answers join
  to the union of the classes, an exit if either may (`join()`); with a `terminating()` they join as before.
- **Which catch is reached.** A `Facts\CatchResolver` (`catches(string $thrown, string $caught): int`, CERTAIN /
  POSSIBLE / NEVER, and a `fingerprint()` in the assumptions' digest) given with `Assumptions::withCatches()`; without
  one the core compares names (the same class or `Throwable` CERTAIN, else POSSIBLE). At the scope tier the feed
  hands the facts `Facts\PhpstanCatchResolver` (PHPStan's `ObjectType::isSuperTypeOf()`, a class PHPStan does not know
  compared by name), used by `ScopeFacts::flow()` unless the assumptions give their own; it is public, so a consumer may
  give it to the syntax tier's `flow()` too.
- **The path.** From the operation, through the tries around it from the innermost (`VariableEffects::terminations()`,
  recorded per operation by the builder: each try's catches, its finally's entry and end, the try around it): each
  catch some remaining class may be of is reached (a class surely taken is no longer remaining; nothing after the
  catch taking the last one is reached, neither a later catch nor the exit); a `finally` on the way (of a try whose
  body or catch holds it) is entered and its end goes on outwards as the remaining classes do (the edge is added to the
  finally's end for every path through it: sound, imprecise, as "one finally block serves every way out"); what
  remains leaves the body (the exit); an exit goes to the exit directly. The operation's block loses its throw edge,
  and a block leading only to it throws as before its effect (above). `getCaught()`: CERTAIN when every class is surely
  taken and it cannot exit, NEVER when no catch is reached, else POSSIBLE; kind `throw` (`neverCall` when it may also
  exit, `exit` when it only exits).
- **Examples** (`TerminatingOperationTest`, syntax tier with a consumer's resolver of the runtime's classes):
  `stop()` throwing `LogicException` or `RuntimeException` in `try { $x = 2; stop(); } catch (LogicException) { echo $x; }
  catch (DomainException) { echo $x; } catch (UnexpectedValueException) { echo $x; }`: the `DomainException` catch
  is not reached from the stop (only `$x = 1` reaches its echo, CERTAIN; by name all three catches get `$x = 2`); a
  `DomainException` under `catch (LogicException)` then `catch (Throwable)`: the Throwable catch only from the try's
  earlier positions, the end runs CERTAIN; a `RuntimeException` through an inner `finally` past an outer `catch
  (LogicException)` leaves the body (the echo after runs POSSIBLE), a `LogicException` is taken there (CERTAIN). Scope
  tier (`TerminatingScopeTest`, `Fixtures/ScopeFeed/terminating.php`): `clone $form` stated as throwing a
  `NotImplementedException extends LogicException` in `try { … } catch (RuntimeException) { … } catch
  (LogicException) { … } echo $x;`: caught CERTAIN, the final echo runs CERTAIN (syntax tier: caught POSSIBLE, the
  echo POSSIBLE); under `catch (RuntimeException)` only: caught NEVER.
- **What it does not do.** The earlier effects of the try keep their own throw positions, so a write two effects
  before the operation still reaches every catch; `terminating()` keeps every catch reached (spaghetti's and nette's
  calls unchanged). The composer: `TerminatingOperations::throwsAt()` may answer several classes as `A|B`, a path
  leaving by each (`SoundnessTest`, `ScopeReach::clonedThrowsEitherClass()`: a `RuntimeException` path past a `catch
  (LogicException)` leaves the try); the composer already decides a catch by PHPStan's classes.
- **For phpstan-spaghetti, later.** Once PHPStan can type an include's throws (the upstream request "An extension cannot
  give an include a throw type"), `FileFlow::assumeTerminating()` states `throwing($ends)` for the thrown classes of
  `Typing\IncludeEnds` (an `''` entry, an exit, as `$orExit`; only `''`: `exiting()`), with
  `Assumptions::withCatches()` of a resolver over PHPStan's classes (`PhpstanCatchResolver` with its reflection
  provider) or through the scope tier's flow, which uses it already (`scope()->flow(null, $assumptions)`). Until then it
  keeps `terminating()`.

### A file's top level completed by its consumer (2026-12-04)

`ScopeFeed` marks a function-like complete at PHPStan's return statements node of it; a file's top level had no such
signal: phpstan-spaghetti inferred the end from its own end marker or from an `UnreachableStatementNode` holding it.
PHPStan 2.4.0 (checked in its sources) has no public signal after a file's top-level walk: `FileNode` is delivered
before the walk; `ExecutionEndNode` and the return statements nodes are emitted for function-likes only
(`StatementsHandler::doProcessStmtNodes()`, `$shouldCheckLastStatement`); `NodeScopeResolver::processFileNodes()`
returns the file's dependencies after the last statement with no node; the collected data are handed to rules once, at
the end of the whole analysis (`CollectedDataNode`), not per file. So the API is explicit:
`ScopeFeed::completeFile(array $stmts, VariableEffects $facts): bool` completes the facts of the top level built over
exactly these statements (a `{main}` function holding them) and the closures and arrow functions it declares; the
functions and classes it declares are bodies of their own (completed at their return statements nodes); false when the
facts are not of these statements. The consumer calls it when its walk of the statements returned (its own
`processFileNodes()` pass, a `ScopeWalk` through `ScopePass`, which completes on its own, or PHPStan's analysis of the
file). Upstream request (for phpstan-spaghetti's `phpstan-upstream.md`): a node after a file's top-level walk (an
`ExecutionEndNode` for the file, or a `FileEndNode` with the final scope) would let a rule know the top level ended
without a marker of its own; the issue text is ready in
[upstream-reports/file-end-node-request.md](upstream-reports/file-end-node-request.md).

### The scope pass moved for the template value typer (2026-12-05)

phpstan-nette's `Latte\Bridge\Tracing\ScopeValueTyper` walked its bodies itself through PHPStan's internals; that walk
is the core's now, and one walk serves both the typer's types and the body's scope tier.

**The core's gaps closed** (`86364d8`):

- `Facts\ScopeWalks` (service `orisai.trace.scopeWalks`, autowired) makes a `Facts\NodeScopeWalk` for a method of a
  class-like (`ofBody($file, $method, $classLike, ?$usingClass)`: a trait's method entered for the using class and
  renamed and re-scoped by the using class's last alias, as `TraitUseHandler` does), a function (`ofBody($file,
  $function)`) or a file's top level (`ofFile($file, $stmts)`, `processFileNodes()`). `NodeScopeWalk` is the only class
  of the core reaching PHPStan's walk internals (listed in item 5 of the checklist above; `phpstanApi.*` ignored for
  its path). `walk()` returns the files the walk depended on, file and used-trait dependencies resolved by
  `DependencyResolver::resolveFileDependencies()` with no analysed files, sorted, the body's own file left out; null
  when PHPStan threw (nothing walked whole). `dependedOnClasses()` hands the resolved classes to a caller recording the
  values extensions declare (phpstan-nette's `ValueDependencyCollector` frame).
- `ScopePass::stage($facts, $walk, $context, $observe)`: the walk runs once; `$observe` sees every node first (the
  typer's type collection); what the walk feeds goes into a scope tier of its own per body (`ScopeFeed::feed(…,
  $into)`), and enters the facts only on `ScopeStage::keep()` (`ScopeFacts::adopt()`, a join as feeding is, then
  `complete($context)` and the dependencies). A caller whose walk an open question cut (a provisional pass) does not
  keep it, so no provisional answer reaches a body's facts and the scope tier stays a function of the walks kept. A body
  complete in the context is walked for `$observe` only, feeding nothing (`passes()` and `fed()` unchanged); without
  `$observe` not at all. `run()` is `stage()` then `keep()`, answers unchanged.
- Tests: `NodeScopeWalkTest` (`Fixtures/ScopeWalk`): a method's walk observed and staged (the dependencies `Helper.php`,
  as many nodes fed as observed, nothing in the facts before `keep()`; after it `if (false)` NEVER, a by-value
  argument's write NEVER, a `@param-out` by-reference one CERTAIN, the closure complete; a second stage or run walks
  only for the observer, digest unchanged), a staged walk not kept feeds nothing, a trait's method walked for its
  user under the alias (`built`, in the trait's context), a function and a file's top level, a class PHPStan cannot
  find (null, nothing completed). `ScopePassTest`, `TraitContextsTest`, `ScopeFactsTest`, `SelectionDifferentialTest`,
  `ControlFlowDifferentialTest`, `ObjectDifferentialTest` unchanged at 0 differences.

**Cost, counted** (phpstan-nette's `tools/profiling/generate.php` app, 30 presenters, 50 form controls, 15 grids, 30
scripts, 300 models, one process, `ScopePass::passes()`/`fed()` at shutdown): before the move 0 passes (the typer
walked 60 bodies itself, uncounted), after it 60 passes feeding 5024 nodes, the same walks; the findings are
byte-identical (8632 lines), the wall time the same (43.8 s and 44.0 s, one run each, load 6). A warm run (result
cache kept) walks nothing before and after (0 passes); `WarmRunCostSpawnTest` pins its `computing()` counts unchanged.

**phpstan-nette's side** (its `variable-effects-inventory.md`, "The template value typer on the core's scope pass"):
the typer's walk, its trait renaming (`asUsed()`) and its dependency resolution are deleted; it keeps which body holds
an expression and which expressions it keeps (syntax selections the facts do not answer yet: a file-level "function-like
holding a position" and array items/method receivers are gaps), the class context, the value-dependency frame around
the walk, the descriptions and its stores (format 5 unchanged). A method's or function's walk goes through
`stage()` with the typer as observer and is kept when the pass is storable; a script's is walked directly, observed
only (its top level's facts are not fed: phpstan-nette's read point keeps its own `{main}` facts, a second `{main}`
would not share them). Its forms read point completes the body holding a read the same way
(`Effects\ScopedBodies`) to resolve by-reference arguments between an add and the read.

**Open.** The scope tier of a trait method joins the using classes walked so far, so a consumer asking mid-run sees an
order-dependent join (phpstan-nette's read point takes the syntax tier for a trait's method); a per-context view
(`ScopeFacts` per completed context) would make it order-independent. A file's top level has no shared `{main}` facts
(`VariableEffects::ofStatements()` would let the typer and the read point share them). Both closed on 2026-12-11
([the scope pass's leftovers](#the-scope-passs-leftovers-trait-contexts-a-files-top-level-the-body-holding-a-position-2026-12-11)).

### A thrown class is exact unless stated with its subclasses (2026-12-06)

The owner's ruling on the open question of the catches by class: a class a consumer states is exact (the code throws
`new X`), unless the consumer states "X or a subclass". Before, the two layers disagreed: the facts'
`PhpstanCatchResolver` decided by `ObjectType::isSuperTypeOf()` (a stated `LogicException` under `catch
(DomainException)` POSSIBLE: a subclass may be one), the composer's `catches()` by `isSubclassOfClass()` (provably not
caught). Asked first: "Check how phpstan works with throws annotations - like overriding exact thrown exception by an
interface, so we don't expect throw more narrow than is possible."

**How PHPStan 2.4.0 treats thrown types** (read in the phar's sources, paths under `src/`):

- `@throws` is a PHPDoc type of any kind: a class, an interface, a union, `void` (`PhpDoc/ResolvedPhpDocBlock::
  getThrowsTag()`); `getThrowType()` of a function or method returns it, or null without a tag
  (`Reflection/Php/PhpMethodReflection::getThrowType()`). A method without its own tag inherits the parent's, its own
  replaces it (`ResolvedPhpDocBlock::mergeThrowsTags()`). That an override's type is covariant is checked only with
  `exceptions.check.throwTypeCovariance`, off by default (`conf/config.neon`, `Rules/Exceptions/
  MethodThrowTypeCovarianceRule`): an override may declare a wider or an unrelated type, and a call is priced by the
  method of the receiver's declared type, not by the override that runs.
- A call's throw point (`Analyser/ExprHandler/Helper/MethodThrowPointHelper::getThrowPoint()`,
  `Analyser/ExprHandler/FuncCallHandler::getFunctionThrowPoint()`): a dynamic throw type extension's type first
  (explicit, `canContainAnyThrowable` false; null or `void`: none); then the `@throws` type (conditional types
  resolved): explicit with `canContainAnyThrowable` TRUE, `void` none; without a tag a `never` return gives an explicit
  `Throwable`; otherwise an implicit point with `exceptions.implicitThrows` (default true; a built-in called without
  arguments and requiring none excepted). Implicit points are also made by `new`, includes, `eval`, `yield`, a
  property fetch that may run a hook, an `ArrayAccess` offset read (`offsetGet()`'s throw type), a `__toString()`
  conversion (its throw type), `foreach` over a `Traversable` (`getIterator()`'s type), and explicit ones by `/` and `%`
  with a possibly zero divisor (`DivisionByZeroError`), an assignment to a native-typed property of an incompatible
  value (`TypeError`), a `match` without a default (`UnhandledMatchError`), `throw` (the thrown expression's type,
  `canContainAnyThrowable` false, `ThrowHandler`); a clone none of its own (`CloneHandler`); a statement's own
  `@throws` replaces the points of the statement (`StatementsHandler::getOverridingThrowPoints()`).
- Every such type is an `ObjectType` or a union of them: the class or any subtype. PHPStan has no exact class type (a
  final class aside): `throw new X` is typed `X`, so PHPStan takes even it as "X or a subclass".
- A catch (`Analyser/StmtHandler/TryCatchHandler`) takes a throw point unless `isSuperTypeOf()` is `no`: explicit
  points first, the implicit ones when no explicit one matched, only `throw`s matched, or the catch is of `Exception`,
  `Error` or wider; a `Throwable` catch takes everything, and the points of a `canContainAnyThrowable` call whose
  declared types were all caught before keep an implicit `Throwable` fallback for the tries around
  (`subtractCatchType()`, then `createImplicit()`). A catch no point matched is `catch.neverThrown`
  (`Rules/Exceptions/CatchWithUnthrownExceptionRule`, unchecked classes too with the default
  `reportUncheckedExceptionDeadCatch: true`). So PHPStan's dead catch trusts a `@throws` as the complete list for any
  catch narrower than `Throwable`: a documentation convention, not what the runtime guarantees (an `Error` from any
  call, an override's own exception, a subclass PHPStan's type stands for).
- `ObjectType::isSuperTypeOf()`, `yes` when the thrown class is the caught one or below it; `maybe` when the caught class
  is below the thrown one, and between an interface and a class, which another hierarchy may implement; `no` for two
  unrelated classes and for a final class not implementing the interface on the other side
  (`PhpstanCatchResolverTest`).

**The rule.** A class that comes from PHPStan (a declared `@throws`, a `never` return, the type of a thrown expression,
a dynamic throw type extension) is "that type or any subtype", `ThrownClass::orSubclass()`, never exact; an interface or
an abstract class is never exact even when stated so. Only a class a consumer knows was constructed (`new X`, a
vendor's `throw new X` it read) is exact. A catch is CERTAIN only when every class thrown is the caught class or below
it; NEVER only when PHPStan proves them disjoint (for an exact class: not below the caught one); POSSIBLE otherwise. A
union is the list of its classes, each decided on its own (CERTAIN only when every one is surely taken, a catch reached
when any may be); an intersection given as the list of its members is decided soundly but less precisely (CERTAIN
needs every member taken, NEVER every member disjoint). A `@throws` with `canContainAnyThrowable` does not bound what a
call throws at all, so the core does not narrow a catch by it: no core code reads `getThrowType()`, the scope tier
states a call that never returns as throwing any class or exiting (below), and `CallScope::getEffect()`'s defaults
never state a termination.

**The API.** `Facts\ThrownClass` (`exactly()`, `orSubclass()`, `of()` of a name or a `ThrownClass`, `getName()`,
`isExact()`, `key()`: `X` or `X+`). `CallEffect::throwing()` takes names (exact) and `ThrownClass`es;
`getThrownClasses()` returns `ThrownClass`es; a class stated both ways joins to "or a subclass";
`terminating($class)` is exact (it decides no catch: by name, a catch of the class or of `Throwable` CERTAIN, any
other POSSIBLE, right either way). `CatchResolver::catches(ThrownClass $thrown, string $caught)`; `PhpstanCatchResolver`
NEVER for an exact class not below the caught one. `Compose\TerminatingOperations::throwsAt()` returns a list of names
and `ThrownClass`es (was `?string`, `A|B`); the composer decides its catches with `PhpstanCatchResolver` too (a path
carries the class's `key()`).

**Tests.** `PhpstanCatchResolverTest` (16 pairs, exact and or-subclass: narrower and wider catches, a user subclass,
interfaces implemented or not by final classes, an interface thrown under a class, an abstract class, unknown classes),
`TerminatingScopeTest::testAClassThrownExactlyOrWithItsSubclassesReachesTheCatchesPhpstansClassesDecide`
(`Fixtures/ScopeFeed/thrownClasses.php`: exact `LogicException` under `catch (DomainException)` caught NEVER, or a
subclass POSSIBLE; under `catch (LogicException)` CERTAIN both; an interface or a subclass under a final class not
implementing it NEVER, under `RuntimeException` POSSIBLE; a union of an exact final class and a class or a subclass
CERTAIN under both catches, POSSIBLE under one), `TerminatingOperationTest` (the exact `RuntimeException` no longer
reaches `catch (UnexpectedValueException)`, a `RuntimeException` or a subclass does), `SoundnessTest`
(`ScopeReach::clonedThrowsExactlyPastANarrowerCatch()`, `clonedThrowsASubclassIntoANarrowerCatch()`). What changed, counted:
[flow-rulings-differential.md](flow-rulings-differential.md#1-a-thrown-class-is-exact-unless-stated-with-its-subclasses).

### Only a position that may throw leads into a try's catches (2026-12-06)

The owner's ruling: a plain statement inside a `try` is no longer a place the try's catches are entered from. Before,
every position of a try had a throw edge to its handler ("a statement may throw anywhere"), so in `try { $a = 'x';
$b = 'y'; require $file; } catch (LogicException $e) { echo $a; }` the catch was entered before `$a = 'x'` and its
echo could see `$a` undefined even with the include stated as throwing only a `RuntimeException`.

**PHPStan's throw points** (2.4.0, `Analyser/ExprHandler/*`, `Analyser/StmtHandler/*`, read for this): a statement
has none of its own; its expressions make them: calls (implicit unless typed, above), `new`, includes, `eval`,
`yield`, a property fetch that may run a hook, an `ArrayAccess` offset read, a `__toString()` conversion, `foreach`
over a `Traversable`, `/` and `%`, an assignment to a native-typed property, `match` without a default, `throw`.
A variable assigned a literal makes none. PHPStan ignores what the runtime adds without an expression asking for it:
a warning an error handler turns into an exception (an undefined variable, offset or property, an array to string
conversion), a destructor run by overwriting or unsetting the last reference, `Error`s of the engine (memory, a
recursion limit).

**The rule** (`VariableEffectsBuilder::cannotThrow()`, a syntax-tier whitelist, sound by construction: what it does not
list keeps its throw edge): a statement no operand makes throw is
- a plain variable (named, not `$this`) assigned or `??=` a literal (an integer or float, signed; a string without
  interpolation), `true`/`false`/`null`, `X::class` of a written class name (resolved at compile time, no autoload),
  or an array of these with literal keys and no unpacking;
- a plain variable bound by reference to another (`$a = &$b` creates `$b`, no warning);
- `unset()` and `global` of plain variables; `static` of plain variables with such defaults; an empty statement.

Not on the list, so still throwing: a copy of a variable (`$a = $b` warns when `$b` is undefined, and a handler may
throw), any constant (`FOO`, `X::BAR`: autoload, an undefined constant `Error`), `static::class`, compound assignments
(`.=` converts), offsets and properties, conditions and every other statement. One gap, the ruling's: overwriting or
unsetting a variable may run a destructor that throws; PHPStan does not model it either, and the facts accept it.

**The flow.** A try's position that may throw starts a block of its own (the block before it ends there) and its block
carries the throw edge; a block of only quiet statements has none, so the catches and the finally are entered only from
the positions that may throw (and from their blocks' ends, "after any effect" as before). The scope tier uses the same
rule: PHPStan's own throw points are not handed to a rule's callbacks per expression (only a body's
`StatementResult::getThrowPoints()` through `ReturnStatementsNode`), a later refinement could take them from there.

**Tests.** `ThrowPositionsTest` (31 statements, each alone in a try before a call: the catch's echo runs NEVER after a
quiet one, POSSIBLE after one that may throw; the ruling's example with the include stated as throwing a
`RuntimeException` past `catch (LogicException)`: the echo runs NEVER, POSSIBLE without the statement),
`ControlFlowTest`, `TerminatingOperationTest` (the expectations of writes of literals in a try), the differential
bodies generate literal writes (`GeneratedBodies`). What changed, counted:
[flow-rulings-differential.md](flow-rulings-differential.md#2-only-a-position-that-may-throw-leads-into-a-trys-catches).

### A call that never returns exits or throws any class (2026-12-06)

The owner's ruling: a function or method that never returns may `exit` as well as throw, so its path splits into both
outcomes: the exit reaches no catch and no `finally`, the throw reaches the catches its class may be taken by (by class,
above; the class is unknown, so any catch, `Throwable` taking it surely). PHPStan agrees: a `never` return without
`@throws` is an explicit `Throwable` throw point, and a function that always exits is declared `never` too.

- **The scope tier** (`ScopeFacts::flow()`): each call the feed says never returns (`CallScope::neverReturns()`) is a
  termination routed as `CallEffect::throwing(null, orExit: true)` (`VariableEffects::neverReturning()`), unless the
  assumptions state the operation themselves: its path goes to the exit and to every catch around it until a catch of
  `Throwable`, through each `finally` on the way; the stopping point (`neverCall`) is caught POSSIBLE inside a try that
  has a catch, NEVER outside. Before, the path went to the exit, the block kept its throw edge and the stopping point
  was caught NEVER, a finally reached through the throw edge as well. `ControlFlow` no longer takes a list of never
  calls (`__construct($node, $effects, $flow, array $scope = [], array $terminations = [])`, internal).
- **The composer**: the paths running on from a call declared `never` (a method's or function's native return type,
  read or not), one a consumer's `TraceHooks::terminates()` says terminates, a modelled boundary call declared `never`
  and an unread one, leave both by `Flow::EXIT` and by `Flow::THROW` (before: by a throw only). The throw carries no
  class (`THROWN` unset: every catch POSSIBLE, `Throwable` CERTAIN, as before).
- **Tests.** `ScopeFactsTest::testANeverCallExitsOrThrowsAnyClassToTheCatchesAround` (`try { $m = 1; stop(); $m = 2; }
  catch (…) { echo $m; } finally { print $m; } $m = 3;` with `catch (Throwable)` and `catch (LogicException)`: the
  stopping point caught POSSIBLE, runs CERTAIN, the catch's and the finally's prints run POSSIBLE and see `$m = 1`, the
  exit sees `$m = 1` or `$m = 3`; before: caught NEVER, the rest the same), `SoundnessPhp85Test::
  testACallThatNeverReturnsExitsOrThrows` (`Fixtures/Soundness85/NeverReturning.php`, parsed as PHP 8.5 because a PHP
  7.4 runtime's PHPStan does not read `never` as a type: the exit carries `halting` without the finally, the catch
  runs on the throw). What changed, counted:
  [flow-rulings-differential.md](flow-rulings-differential.md#3-a-call-that-never-returns-exits-or-throws-any-class).

### The composer enters a catch from the positions of its try (2026-12-06)

The composer (`Composer::tryNode()`) entered every catch with the paths the try started on (and, for a
`ConvergingState`, the paths after each statement and call of the try in its body), as if only the try's first
statement could throw: what an earlier call of the try did was invisible in a catch entered from a later one
(`try { $x->a(); $x->b(); } catch (E $e) { use($x); }` saw the state before `a()`, never the state after it that `b()`
throws in), and a statement that cannot throw was treated as possibly not run. The facts follow the rulings above; the
composer now does too.

- **The positions.** In a try, each node of its body's program that may throw is a position (`Composer::throwingAt()`):
  a call (`CallSite`: a method or function call, a `new`, a callable invoked), a property access (`PropertyAccess`,
  a hook or `__get()`/`__set()` may run, a typed property may refuse), a method PHP calls by itself (`MagicCall`:
  `offsetGet()`, `__toString()`, `getIterator()`, `count()`, …) and a statement `VariableEffectsBuilder::cannotThrow()`
  does not take (the same whitelist as the facts', `Ir\Leaf::mayThrow()`). The paths before and after each position
  leave by a throw of an unknown class (the facts' "the block of a position throws, and so does its end"); nested
  branches, loops and tries of the same body included, the positions of a catch when the try has a `finally` or an
  outer try of the body holds it, those of a `finally` when an outer try of the body holds it.
- **The catches by class.** Such a throw carries no class: a catch of `Throwable` takes it surely, any other catch may
  (`Composer::catches()`), so a catch after a `catch (Throwable)` is entered from no position. A throw of the code
  keeps its class as before (`throw new X`, a clone or include a domain states through `TerminatingOperations`, which
  on that path is the statement's only throw: its position adds nothing there), a call that never returns leaves by an
  exit and by a throw of any class (ruling above), an exit reaches no catch and no `finally`.
- **One position per call.** An entered body is one position: the paths before the call and after it enter the
  catch, and what the body throws by itself comes as its own paths (with their classes). The positions inside the body
  are not positions of the caller's try: a throw from the middle of a callee after part of its effects is approximated
  by the paths before and after the call, sound for a domain whose state grows along a path (each effect only adds) and
  not for one that undoes an effect inside the callee. The facts take a call as one position too.
- **Out of the try.** A position's throw that no catch surely takes leaves the try by its throw, through its `finally`,
  to the tries around it in the same body; past the body's outermost try it is dropped: outside a try no position's
  throw is a path (the composer never materialised them there, and a consumer's ways out of a body are unchanged).
  A `finally` returning or throwing replaces it (`try { a(); } finally { return; }` runs on after a throw of `a()` with
  the state before `a()`'s effects possible).
- **The finally block** runs on each way out but an exit, once per class pending (the path without its class; running
  on, it leaves the way it came, the class restored).
- **The paths' class does not leak any more.** A path running on from a callable's or a handler's throw (an arm joins
  every way out of what it ran) or from a `finally` that returned kept the path variable `\0thrown`: such paths no
  longer join their siblings, and the stale class decided a later catch. Every way out joined into running paths
  drops it (`Composer::runningOn()`), and so does a `finally` leaving by itself.
- **Bounded.** The paths entering a catch are the paths of the `throw` bucket of the try's body, which joins as every
  way out of a node does: one path per path variables, kept apart by a `PartitionedState` up to `Flow::MAX_PARTITIONS`
  (8), joined past it (`SoundnessTest::testThePathsEnteringACatchJoinAsTheWaysOutOfANodeDo`: twelve marks in a try, a
  catch entered by six paths of a partitioned domain; four for three marks; one for the plain domain).
- **`ConvergingState`** asks for the loop entries only; a catch is entered from the positions for every domain.

**Tests.** `SoundnessTest::testACatchIsEnteredFromThePositionsOfItsTryThatMayThrow` (`Fixtures/Soundness/CatchEntries.php`:
the state after each call, a quiet statement, nothing that throws, a `Throwable` catch first, a stated clone at the
try's start, nested tries, a catch's position through the `finally`, a `finally` returning, a `finally` alone, a loop
breaking through a `finally`), `testThePathsEnteringACatchJoinAsTheWaysOutOfANodeDo`; `SoundnessTest`'s
`ScopeReach::clonedThrowsExactlyPastANarrowerCatch()`/`clonedThrowsASubclassIntoANarrowerCatch()` moved the writes
before the try (a write in the try after a `new` reaches every catch, as in the facts). What changed, counted:
[composer-flow-differential.md](composer-flow-differential.md#1-the-composer-enters-a-catch-from-the-positions-of-its-try).

### The outcome a branch is entered on (2026-12-06)

`TraceHooks::condition()` lets a domain decide a condition on a path; nothing let it assume one, so inside
`if ($form->getParent() === $this) { clone $this; }` or `if (isset($this['f'])) { … }` after a conditional add the
domain did not know what the guard established (phpstan-nette's clone proofs, its design rulings of 2026-12-05). The
facts' `ScopeFacts::conditionAt()` answers only what PHPStan's types decide, not a fact on the trace's path.

- **The hook.** `Compose\ConditionOutcomes` (optional on the hooks, as `TerminatingOperations` is): `assume(Expr
  $condition, bool $outcome, Frame, PathState): ?PathState`, the path with what the domain learns, the path unchanged
  (the default: hooks that do not implement it are never asked, so no existing answer moves), or null when the outcome
  cannot hold on the path, which then does not enter that code.
- **Where it is asked** (`Composer::entering()`, `Compose\AssumedOutcomes`), always after the condition was evaluated
  on the path:
  - an `if`/`elseif` arm on its condition true, every later arm (`elseif`, `else`, the empty `else` of an `if` without
    one) on it false, so `if (!$c) { return; }` leaves the rest of the body entered on `$c`; a `switch` case on
    `$subject == $case` and a `match` arm on `$subject === $condition` (the synthesized comparisons the branch already
    holds), the default on each false; a nullsafe call on `$x !== null` (its condition);
  - an arm of an expression branch on the outcome it is entered on (`Ir\Arm::getAssumed()`, built by
    `SummaryBuilder`): a ternary's arms on its condition, the right operand of `&&` on the left true and of `||` on it
    false, the right operand of `??` and the assignment of `??=` on `isset($left)` false, the skipping arms on the
    other outcome (since 2026-12-11 `!isset($left)` true, and for an element or property of what may be an object
    `!isset($left) || $left === null`, with the implicit tests of the place's containers as arms of their own:
    [the protocol of a presence test](#the-protocol-of-a-presence-test-2026-12-11));
  - a `while` or `for` loop's body on its condition (`Ir\Loop::getCondition()`, a `for`'s last), the paths skipping the
    loop on it false; the paths leaving after a run on it false too, the condition evaluated again after each run
    since 2026-12-11 ([a loop's condition after each run](#a-loops-condition-after-each-run-2026-12-11)), a `do`
    loop's body on nothing (it runs before the condition), the paths leaving it on its condition false;
  - the paths after an `assert()` statement on its condition true (`Ir\Leaf::getAsserted()`), as PHPStan narrows
    (with `zend.assertions` off the code after it runs anyway: a domain wanting the production view ignores it);
    matching PHPStan is the owner's ruling of 2026-12-07).
- **What the core splits** (`AssumedOutcomes`, before the hook): `!$c` is `$c` with the other outcome; `$a && $b` true
  is `$a` true then `$b` true, false is two paths, `$a` false, or `$a` true and `$b` false (evaluation order: `$b` ran
  only on the second); `||` the other way round, `and`/`or` alike; `isset($a, $b)` is `isset($a) && isset($b)`; `$c ==
  true`, `$c != false`, `$c === true` true (and the `false` forms) are `$c` with the outcome, both outcomes for a loose
  comparison, the true one only for a strict one (`$c !== true` leaves `$c` any value but `true`, no outcome of `$c`:
  the comparison comes whole); a path the hook refuses on one way is dropped from that way. More than
  `AssumedOutcomes::MAX_SPLIT` (8) distinct paths from one condition: the condition comes whole instead. Everything
  else comes whole as written: an assignment (`if ($x = $this->find())`), a call, `instanceof`, a comparison. The
  split paths join where the arm's paths join (the end of the branch), unless a `PartitionedState` keeps them apart.
- **Side effects.** The hook is handed the expression after its evaluation ran on the path (its calls, its magic
  methods such as `offsetExists()`, an assignment's write): the outcome is the value it had then, not what evaluating
  it again would give; what a domain learns from it holds until the path changes what decides it (a removal of the
  child a `getParent()` guard established), which the domain's own effects must undo.

**Tests.** `SoundnessTest::testCodeIsEnteredOnTheOutcomeOfItsCondition` (`Fixtures/Soundness/BranchOutcomes.php`; the
toy domain `TracedValueHooks` marks a condition naming `known()` or `->known` with its outcome and refuses the other
outcome of one the path holds for certain): an `if` and the code after it, an `elseif` after a false condition, an
early-return guard (the impossible arm after it not entered), both operands of a true `&&`, the two ways of a false one
(joined at the branch's end: the impossible arm possible; kept apart by `PartitionedMarkState`: not entered), a false
`||`, `=== true`, the arms of a ternary, `&&`, `||`, `??`, a `while` loop's body and the code after it, `assert()`,
a `match (true)` arm, a condition with side effects (the assignment whole), `isset()` of two, nine alternatives
(whole). What changed, counted:
[composer-flow-differential.md](composer-flow-differential.md#2-the-outcome-a-branch-is-entered-on).

**For phpstan-nette (not built here).** Its `AttachmentTraceHooks` (component tree under the attachment domain) would
implement `ConditionOutcomes`:

```php
public function assume(Expr $condition, bool $outcome, Frame $frame, PathState $state): ?PathState
{
	$tree = ComponentTreeModel::tree($state);
	// `$form->getParent() === $c` (either side) true: every object $form may be is a child of the one object $c is.
	if ($outcome && $condition instanceof Identical) {
		foreach ([[$condition->left, $condition->right], [$condition->right, $condition->left]] as [$call, $parent]) {
			if (
				!$call instanceof MethodCall
				|| !$call->name instanceof Identifier
				|| $call->name->toLowerString() !== 'getparent'
				|| $call->getArgs() !== []
			) {
				continue;
			}

			$parents = Values::of($parent, $frame, $state, $this);
			$children = Values::of($call->var, $frame, $state, $this);
			if (count($parents) !== 1 || $children === []) {
				return $state;
			}

			$parentId = array_key_first($parents);
			foreach ($children as $child => $_) {
				$tree = $tree->withParent($parentId)->withPresent($parentId, "\0parentOf:" . $child, [$child => true]);
			}

			return ComponentTreeModel::withTree($state, $tree);
		}
	}

	// `isset($c['name'])`: the name present (held as on the paths adding it) or absent.
	if ($condition instanceof Isset_ && $condition->vars[0] instanceof ArrayDimFetch) {
		$fetch = $condition->vars[0];
		$parents = Values::of($fetch->var, $frame, $state, $this);
		if (count($parents) !== 1 || !$fetch->dim instanceof String_) {
			return $state;
		}

		$parentId = array_key_first($parents);
		$name = $fetch->dim->value;
		if ($tree->presence($parentId, $name) === Certainty::NEVER && $outcome) {
			return null;
		}

		return ComponentTreeModel::withTree($state, $outcome
			? $tree->withPresent($parentId, $name, $tree->held($parentId, $name))
			: $tree->withAbsent($parentId, $name));
	}

	return $state;
}
```

`formsUnder()` reads `children($id)` whatever their names, so the `\0parentOf:` child makes `clone $this` inside the
guard proven where `$form` holds only forms the trace created (`throwsAt()` answers `NotImplementedException`); a
removal of the form (`removeComponent($form)`, `$form->setParent(null)`, `unset($c[…])` of its name) must drop the
synthetic child too, and so must anything making the tree open for `$c`. `isset($c['f'])` on a name a factory serves is
already proven without the hook (the guard runs the factory, ruling of 2026-12-05); for a name added on some paths only
(no factory) the true arm holds it present with what the adds held, the false arm absent, and the clone inside the
true arm is proven when every add held a form. `$form->lookup(X::class, false) === $c` stays no proof (an ancestor,
the children between unknown). The names are phpstan-nette's at 51925ca6 (`ComponentTreeModel::withTree()` is private
there and would be made public; `Certainty` is `Component\Shape\Certainty`); the shape is what matters: refine the tree
by the outcome, null where the tree proves the other one.

### The order of effects within a statement (2026-12-11)

A domain's `TerminatingOperations::throwsAt()` was asked for the clones and includes of a statement before the
statement ran, and an assignment was applied after it, so `[$this->first(), clone $afterFirst]` judged the clone on the
state before `first()` ran, `$this->seen($a = new T(), $a)` handed the call the `$a` of before the statement, and a
clone in an arm of `?:` that a path does not take was judged on that path too, which ended paths PHP runs on.

- **Positions within a statement.** `SummaryBuilder::calls()` lowers the effect-bearing subexpressions of a statement
  in PHP's order, as the IR already held its calls: besides `CallSite`, `PropertyAccess`, `MagicCall` and the
  expression `Branch`, an `Ir\Operation` (a clone or include, after its operand) and an `Ir\Assignment` (an `=`, `=&`
  or compound assignment, after its value and the fetches of its place, before the call that writes an `ArrayAccess`
  offset or a property returns), and a `Jump` for a `throw` or `exit` nested in an expression. Each is a position where
  the composer asks the domain (`throwsAt()` for an operation, `Values::assignment()` for an assignment) and, inside a
  try, where a throw may leave into its catches (an include always may, an assignment when
  `VariableEffectsBuilder::cannotThrow()` does not rule it out, a clone never: the ruling of 2026-12-04).
- **The order is PHP's**, checked on PHP 7.4 and 8.4 (the same apart from 8-only syntax):
  - operands and arguments left to right, then the operation or call; array items key then value; `yield k => v` key
    then value; a named argument where it is written;
  - `new C(f())`: the class is looked up (and autoloaded) before the arguments, the constructor runs after them;
  - an interpolated string converts each part (`__toString`) before evaluating the next; a `.` converts both operands
    after both are evaluated; `echo a, b` evaluates and prints each in turn;
  - an assignment to a nested place evaluates the place's dimensions and the value first and fetches the containers
    after them: `$o[i][k] = v` runs i, k, v, `offsetGet(i)`, `offsetSet(k)`; `$o->a->b = f()` runs f, then reads `a`;
    `$o->a[i] = v` runs i, v, then reads `a`; a compound assignment reads the place after the value
    (`$o[i] .= v`: i, v, `offsetGet`, `offsetSet`; `$o->p .= f()`: f, read, write);
  - a list assignment evaluates its value first, then the targets left to right (each key, its place, `offsetSet`);
  - `$a[$i] = ++$i` takes the key after the increment (a plain variable is read when it is used, not where it is
    written), `t($a = x, ...$a)` sees the new `$a`;
  - a static property's class is autoloaded after the value; a dynamic class expression is evaluated before it;
  - a nullsafe call skips its arguments; a null receiver or an undefined function fails before the arguments are
    evaluated; a clone or a nested `throw` that throws stops the rest of the statement.
- **Splitting a leaf.** A statement holding an operation or an assignment followed by another position, or inside an
  arm of an expression branch, is a split leaf (`Ir\Leaf::isSplit()`): its assignments are applied at their positions
  and the leaf applies only an assignment that is the statement's root (`Ir\Leaf::getCompleted()`), the domain's
  `TraceHooks::leaf()` still sees the statement once, at its end (a domain implementing `Compose\PositionEffects` is
  told its calls and assignments where they run since [per-position domain hooks](#per-position-domain-hooks-2026-12-11)). A statement whose operation or assignment comes last
  (the common `$x = f()`, `return clone $this`) is not split and runs as before, so the cost is bounded by the
  statements that need the order.
- **Sound where the order is not established.** What the IR does not order stays joined as before: the domain's
  `leaf()`, the exposure of a scope to an include, `eval()` or `extract()`, the callables a statement creates, and the
  observer run once per statement. (`empty($o[i])` and `$o[i] ?? x` calling `offsetExists()` then `offsetGet()` were
  not modelled here; they are since [the protocol of a presence test](#the-protocol-of-a-presence-test-2026-12-11).)
- **A `throw` or `exit` nested in an expression** ends the paths taking it (`$x ?: throw …`, `$a ?? exit()`), the other
  arm runs on; a `match` arm's `throw` is the same jump. A nested assignment in a `for` loop's expressions or a
  `switch` case condition is now applied where it runs (they have no leaf).

Measured in [statement-order-differential.md](statement-order-differential.md).

### The scope pass's leftovers: trait contexts, a file's top level, the body holding a position (2026-12-11)

The open items of [the scope pass moved for the template value typer](#the-scope-pass-moved-for-the-template-value-typer-2026-12-05).

- **A trait method per using class.** What is fed today: one `VariableEffects` per trait method (a shallow clone of
  it per using class shares the facts, `VariableEffects::of()`), its scope tier the join of every class whose walk fed
  it, in the order they came (`TraitContextsTest`: after `Returning` alone `$x` is written for certain, after
  `Ending` too it may be). PHPStan does analyse the method once per using class, so the stage does run per using class
  already (`ScopeWalks::ofBody(…, $usingClass)`, `ScopePass::stage(…, $context)`); what was missing was keeping each
  class's walk apart. Now `ScopeFacts::inContext($class)` is the tier one class's walks fed alone, null until a walk
  completed the body in that class (the joined tier is unchanged, it is what an asker not knowing the class reads);
  `inContext('')` is the tier itself for a body completed in its own context. Both feeding routes fill it:
  `ScopeFeed::feed()` in a trait scope (PHPStan's own walk, through a rule) and `ScopeStage::keep()` (internal
  `ScopeFacts::ofContext()`). Tested with a toy stage: `NodeScopeWalkTest::testATraitMethodKeepsTheScopeTierOfEachUsingClassApart`
  (the two classes of `TraitContextsA`, staged in turn: each class's view answers its own write, unchanged by the
  other's, the joined tier both as possible) and the `TraitContextsTest` probe through `ScopeFeed` in both orders.
- **A file's top level.** `VariableEffects::ofStatements($stmts, ?$phpVersionId)`: the facts of statements no
  function-like holds, one `{main}` function per list (and PHP version) kept on its first statement, so every consumer of
  one parse shares them; `VariableEffects::STATEMENTS_NAME` is `{main}`. A `ScopePass` over `ScopeWalks::ofFile()` stages
  and keeps them (completing them in `''`), `ScopeFeed::completeFile()` accepts them. Tested:
  `NodeScopeWalkTest::testAFileTopLevelSharesItsFactsAndIsStagedAsABody` (`if (false)` decided NEVER after the keep).
- **The typer's syntax lookups.** `VariableEffects::declarationsAt($start, $end)`: the function-likes of a body holding
  a span of file positions, outermost first through the declarations of each (a method of a class the top level
  declares, then a closure of the method), what phpstan-nette's `ScopeValueTyper::locate()` searches with `NodeFinder`
  (tested: `testThePositionsOfAFileBelongToTheFunctionLikesDeclaredAroundThem`). Its other two selections stay its
  own: `context()` hashes the source outside the other bodies' statements (a cache key over text, not a question of the
  facts), and `wanted()` selects the expressions whose PHPStan type the template sees (assigned values, array items,
  arguments, method receivers), a choice of the typer's, not of the core.

**What the dependents gain** (patches in [statement-order-differential.md](statement-order-differential.md#2-the-scope-passs-leftovers)):
phpstan-nette's forms read point can answer a trait method's read in the class the trace is in
(`inContext($class)`) instead of falling back to the syntax tier, and complete a script's `{main}` through a pass over
`ofFile()`; its typer can feed the script's top level instead of only observing it, share the read point's `{main}`
facts and drop `locate()`. phpstan-spaghetti's `FileFlow` and `FileVariables` build two `{main}` facts per file today;
`ofStatements()` makes them one. Nothing changes for a dependent not adopting them: the joined tier, `of()` and
`completeFile()` answer as before.

### The positions of a body entered inside a try (2026-12-11)

A call the composer enters was one position of the caller's try: the catch saw the paths before and after the call
and what the body threw by itself, not the paths at the body's own positions that may throw, so a callee undoing an
effect it made before a throw was not seen half-way (`$this->open(); include $file; $this->close();` in the callee,
the caller's catch never saw it open). Now a position throws to every try open in any activation, not only in its own
body (`Composer::$open`, the count of the tries and `finally` blocks open across activations, kept with the per-activation
`catching`): inside a body entered from a try, each position that may throw adds its paths to the body's throw
bucket, which leaves through the call (`leaving()`, the callee's locals dropped) to the caller's try, through any
intermediate body and its own `finally`. A throw of a position is dropped only past the outermost try open in any
activation, so a body entered with no try open anywhere composes as before. Nothing else changes: the call stays a
position of its own (a call may fail before the body runs), a body's explicit throws and the class they carry are as
before, and an implicit throw still carries no class (every catch may take it).

Tested (`SoundnessTest`, `CatchEntries`): with `PartitionedMarkState` the catch around a call of a body marking `m1`,
`m2`, `m3` is entered by four paths (before the call, after each mark), two before; past the callee's own `try …
finally` by eight (each mark with and without the finally's, whose own call may throw); a body with a try entered
with none open drops them as before. The cost is more paths entering a catch of a try that calls into bodies, joined
per partition as before; measured in [statement-order-differential.md](statement-order-differential.md#3-the-positions-of-a-body-entered-inside-a-try).

### The protocol of a presence test (2026-12-11)

`isset()`, `empty()`, `??` and `??=` do not read their place as an expression does: PHP tests each element or property
on the way (`offsetExists()`, `__isset()`, a get hook) and reads it (`offsetGet()`, `__get()`) only where the test held.
The IR had `isset($o[i])` as `offsetExists()` of the last element alone and every other construct as a plain read
(`offsetGet()`, `__get()` unconditionally, `isset($o->p)` running `__get()`, `unset($o->p)` too), so a domain saw a
read on paths that never make it and never saw the test. The owner ruled "I'd model it".

**What PHP does**, checked on PHP 7.4.33 and 8.4 with an `ArrayAccess` class and a class with `__isset()`/`__get()`/
`__set()`/`__unset()` logging their calls (the same on both, the hook rows 8.4 only; `i`, `k` stand for operand
expressions, `x` for the right operand):

| construct | calls in order | when the test holds and the read gives null |
|---|---|---|
| `isset($o[i])` | i, `offsetExists(i)` | true: no read (`isset()` is the test's truthiness, `"0"` false) |
| `empty($o[i])` | i, `offsetExists(i)`, where true `offsetGet(i)` | true (empty) |
| `$o[i] ?? x` | i, `offsetExists(i)`, where true `offsetGet(i)`; x where false or the read gave null | x runs |
| `$o[i] ??= x` | as `??`, then where it fell through x, `offsetSet(i)` | x and `offsetSet()` run |
| `isset($o[i][k])` | i, k, `offsetExists(i)`, where true `offsetGet(i)` and `offsetExists(k)` on the result | the inner test is false |
| `empty($o[i][k])`, `$o[i][k] ?? x` | i, k, `offsetExists(i)`, `offsetGet(i)`, `offsetExists(k)`, `offsetGet(k)`, each read only where its test held | |
| `$o[i][k] ??= x` | the above, then x, `offsetGet(i)` again (the fetch for writing), `offsetSet(k)` | |
| `isset($m->p)`, `empty($m->p)`, `$m->p ?? x`, `??=` | `__isset(p)`, where true (not for `isset()`) `__get(p)`, `??=` then x and `__set(p)` | as for elements |
| `isset($m->a[i])`, `$m->a[i] ?? x` | i, `__isset(a)`, `__get(a)`, `offsetExists(i)`, … | |
| `isset($o[i]->{f()}[k])` | every operand first (i, f, k), then the tests and reads outermost first | |
| `isset($a, $b[j])` | each place in turn; j is not evaluated where the first is not set | |
| `isset(f()[i])`, `isset($m->p->get()[i])` | the base as an expression (`__get(p)`, `get()`), then i, then the tests | |
| declared accessible property | no call (`isset($m->declared)`) | |
| hooked property (8.4) | `isset()`, `empty()`, `??`: the get hook once, no magic; `unset()` fails (`Error`) | `??` runs x |
| `unset($o[i][k])`, `unset($m->a->b)`, `unset($m->a[k])` | the operands, the fetch of the containers (`offsetGet(i)`, `__get(a)`), then `offsetUnset(k)` / `__unset(b)` | |
| plain array of objects, `$arr[i][k] ?? x` | i, k, `in.offsetExists(k)`, `in.offsetGet(k)` | |

**The IR** (`SummaryBuilder::tested()`): the base of the place as an expression, the operands of its fetches left to
right (`operandsOf()`, shared with a written place), then from the outermost container in (`presence()`):
- the container's test: a `MagicCall` `offsetExists(k)` for an element, a `PropertyAccess` of kind `ISSET` for a
  property (the composer runs its get hook, else `__isset()` where the class does not declare the property, the same
  decision as `__get()`'s);
- an expression `Branch` whose arms are entered on `isset($container[k])` (or `isset($object->p)`, the original fetch
  node wrapped) true and false: on the true arm the read of the element (`offsetGet(k)`, `PropertyAccess` `READ_SET`,
  which runs `__get()` but no hook, the hook having run at the test) and the next level; the false arm empty;
- `isset()` stops after the last test (no read, no branch: an enclosing condition already tells its outcome); several
  places are each tested on the true arm of the previous one's `isset()`;
- `??` and `??=` then the existing branch for the right operand, now on `!isset($left)` true, or where the last
  container may be an object on `!isset($left) || $left === null` true (the core splits it: the test false, or the
  test true and the read null), the skipping arm on that condition false; `??=`'s arm holds the value, the fetches of
  the containers for writing (`fetchesOf()`) and the write (`offsetSet()` or a `PropertyAccess` write), which it did
  not before for an element;
- `unset()` of an element or a property: the operands, the fetches of the containers, then `offsetUnset()` or a
  `PropertyAccess` of kind `UNSET` (`__unset()`; the read of the place is gone).

`isset($left)` handed to `ConditionOutcomes::assume()` is PHP's `isset()` of that place for every receiver: the test's
outcome for an object (`offsetExists()`, `__isset()`), "set and not null" for an array, a variable or a declared
property. So on an array the arms say what `isset()` would, and a domain refusing an outcome contradicting one it holds
drops exactly the impossible paths (the test false and the right operand skipped). The right operand's condition keeps
the read apart from the test: a domain whose containers never answer null for a present element (a component
container) may refuse `$c['x'] === null` true where it holds `x` present.

**Where it is lowered.** The builder is syntactic: a container is taken to be an object unless it is an array literal,
a scalar, or a request superglobal (`$_GET`, `$_POST`, `$_COOKIE`, `$_FILES`, `$_SERVER`, `$_ENV`, `$_REQUEST`) or an
element of one (`mayBeObject()`); there it lowers no test, no read and no branch (`$_GET['a']['b'] ?? 1` is the
`??` branch alone, as before). Everywhere else, a plain array included, each tested element costs one `MagicCall`
and one two-arm branch per level; the composer runs a `MagicCall` only where a path holds an object of the trace whose
class declares the method (one `Values::of()` per path), and a branch whose arms change nothing joins its paths back
into one, so the paths of a domain that does not implement `ConditionOutcomes`, or learns nothing from the test, do
not multiply. Leaves are not split by it (a presence branch holds no operation or assignment of its own).

**Throwing.** Each test and read is a position that may throw inside a try (a `MagicCall`, a `PropertyAccess`), as
any call; the test of a declared property runs nothing and its position is still a position.

**Tests.** `SummaryBuilderTest::testAPresenceTestReadsOnlyOnTheArmItsTestHolds`,
`testIssetOfSeveralCoalesceAssignmentAndUnsetRunInPhpsOrder` (the programs, arms with their outcomes);
`SoundnessTest::testAPresenceTestRunsTheProtocolInPhpsOrder` (`Fixtures/Soundness/PresenceTests.php` over
`MagicHolder`: `isset()` runs `offsetExists()` alone, `empty()`, `??`, `??=` read where it held, the property twins run
`__isset()`, `__get()`, `__unset()`; after a guard holding the element set the read always runs and the right operand
only where the read gave null; after a guard holding it unset no read runs and the right operand always does),
`testAPropertyHookRunsWhereThePropertyIsAccessed` (`isset()` and `??` of a hooked property run its get hook once),
`testBailOutsAndMagicMethods` (`isset($holder->other)` runs `__isset()`, was `__get()`),
`testCodeIsEnteredOnTheOutcomeOfItsCondition` (`isset($this->known['a'], $this->known['b'])` also tells the tests of
`$this->known` and of the first place). Measured in
[statement-order-differential.md](statement-order-differential.md#4-the-protocol-of-a-presence-test).

### A loop's condition after each run (2026-12-11)

The composer evaluated a `while` or `for` loop's condition once, before the loop: the paths leaving after a run of the
body assumed nothing, the condition's calls did not run again, a `for` loop's step expressions ran at the end of the
body (a `continue` skipped them), a `do` loop's condition was the end of its body (a `continue` skipped it too), and
`TraceHooks::condition()` was never asked for a loop, so `while (true)` and `for (;;)` were left after a run as if
their condition could fail.

**What PHP does**, checked on PHP 7.4.33 and 8.4 (the same): a `while` loop evaluates its condition before each run,
and after a run ended or continued; a `for` loop runs its initialisation once, then its conditions (every one, the last
decides) before each run, and after a run ended or continued its step expressions and then the conditions; `for (;;)`
has no condition and is left only by a jump; a `do` loop runs its body first and its condition after each run, after a
`continue` too; a `break` leaves without evaluating the condition; a `continue 2` from an inner loop evaluates the outer
loop's condition; `while ($x = array_shift($q))` leaves with the falsy value assigned.

**The model** (`Ir\Loop::getStep()`, internal: the program each run ends with, the same IR nodes as the evaluation
before the loop for a `while` and a `for` condition, so each statement keeps one identity and `MethodSummary::
getLeaves()` lists it once; null for a `foreach`):

- before a `while` or `for` loop the condition is evaluated as before; the hooks decide it per path (`condition()`):
  a path it holds on for certain does not skip the loop, one it fails on for certain does not enter the body; the
  skipping paths are entered on it false, the body on it true (`ConditionOutcomes`);
- each path ending a run (the body's end, `continue`) runs the step: a `for` loop's step expressions, then the
  condition again; the hooks decide it on each path, a path it may hold on is a way into the next run (the locals and
  fields it carries widen the entry, a `ConvergingState` joins its domain state, as before), one it may fail on leaves
  the loop on it false; a throw or exit inside the step leaves as it does anywhere;
- a `do` loop runs its body on the paths entering it, then the step as above (a `continue` included);
- `for (;;)` (a step without a condition) is never skipped and never left by its condition;
- a `break` leaves without the condition (nothing assumed), a deeper jump counts down as before.

Sound: every path PHP takes out of a loop is still a path (a run's end leaves only where its condition may fail);
"at least as precise" (the owner's ruling for step 5's composer half, 2026-11-30): what is dropped is a path the domain
proves cannot leave (its condition held for certain), what is added is the condition's own effects on the way out, which
PHP runs.

**Tests.** `SoundnessTest::testALoopConditionIsEvaluatedAgainAfterEachRun` (`Fixtures/Soundness/LoopConditions.php`):
the condition's call sees what a run left (`more:T` possible after the loop, was absent), after a `continue` too; a
`for` loop's step after a `continue` (was skipped); a `do` loop's condition after a `continue` (was skipped); `while
(true)` and `for (;;)` left only by their `break` (`after, known('a')=true`, was `known('a')=false` possible and `body`
possible); a `do` loop left on its condition false (no `impossible`); `BranchOutcomes::whileLoop` (the toy domain holds
`known('a')` for good: a run never leaves, only the paths skipping the loop do; was `afterLoop`, `body` possible) and
`whileLoopLeftByABreak` (unchanged, a break assumes nothing). `SummaryBuilderTest::
testLoopsRunZeroOrMoreTimesAndDoAtLeastOnce` pins the step programs. Measured in
[composer-flow-differential.md](composer-flow-differential.md#3-a-loops-condition-after-each-run).

### The catch variable bound (2026-12-11)

`catch (E $e)` assigns `$e` the caught object; the composer entered the catch with `$e` still holding what it held
before the try (`$e = new Traced(); try { … } catch (LogicException $e) { mark('caught', $e); }` marked `caught:T`).
Now each catch entered binds its variable (`Ir\TryNode::getVariables()`, internal; null for PHP 8's catch without a
variable) to an object the trace has no identity for (`ValueId::UNKNOWN`, as a `foreach` over what the trace does not
know binds its value): a thrown object carries only its class on the path (`\0thrown`), so which object was thrown is
not known. Tested: `SoundnessTest::testAThrowNoCatchProvablyTakesLeavesTheTry` (`Catches::catchVariableRebound`:
`afterTry:@unknown, caught:@unknown`, was `afterTry:T, caught:T`). Over phpstan-nette's `tests/Unit` (3,268 tests) the
composer enters 1,101 catch paths, 1,094 with a variable, which held nothing traced on 1,009 and `@unknown` on 85: no
answer moves. phpstan-spaghetti runs no composer.

### Per-position domain hooks (2026-12-11)

The composer applied a split statement's assignments where they run, but asked the domain only at the statement's end
(`TraceHooks::leaf()`) and nowhere at an assignment, so a domain reading the statement's assignments or calls off its
syntax in `leaf()` could not follow the order: phpstan-nette's Latte domain left a template variable assigned before a
render in the same statement out of the render's context (`$this->seen($this->template->a = 1, $this->template->
render())` rendered without `$a`), and its attachment domain answered a `getForm()` later in the statement less
precisely than the separate statements (`$this->seen($i = new TextInput(), $i->getForm())`).

- **The hook** (`Compose\PositionEffects`, optional on a domain's `TraceHooks`, as `ConditionOutcomes`): on the paths
  running each position of a split statement (`Ir\Leaf::isSplit()`), `assigned()` is told each `Ir\Assignment` where
  it completes (after its value and the fetches of its place, on the state before the core writes the place, as
  `leaf()` sees the assignments it completes), `called()` each call written in the statement where it is made (after
  its operands and `beforeCall()`, before the call runs; `Ir\CallSite::inSplitLeaf()`, set by `SummaryBuilder` for the
  calls of a split statement, its arms included), and at the end `splitLeaf(Ir\Leaf)` instead of `leaf()`. An
  assignment with no leaf (a `for` loop's step, a `switch` case's condition) goes to `assigned()` only; no domain saw
  it before.
- **No double application.** A split leaf leaves to the domain exactly `Leaf::getCompleted()` (the statement's root
  assignment, if any); every other assignment of the statement was told to `assigned()` on the paths that ran it and
  never comes again. What a domain takes at `called()` (an effect read off the call's syntax) it does not read again
  in `splitLeaf()`, a choice the domain makes: the core hands every call. Calls PHP makes by itself (`offsetGet()`,
  `__toString()`, a magic accessor) and those of a closure the statement creates are not told.
- **Unchanged**: an unsplit statement goes to `leaf()` for every domain, every assignment in `Leaf::getAssignments()`;
  a domain without the interface sees no change (spaghetti and phpstan-nette's component tree and forms shapes need
  none); the paths into a catch before and after a position (the one after carrying what the domain made of it) and
  the positions of a callee entered inside a try are as before. The cost for a domain without it is an `instanceof` at
  construction and a null check per position.
- **Tests**: `PositionEffectsTest` with a toy domain marking each assignment where it is applied and the marks the path
  held then, counting the hook calls (`PositionAssignmentHooks`, against `LeafAssignmentHooks` reading them in `leaf()`;
  `Fixtures/Soundness/PositionedAssignments.php`): a statement's own assignment and nested ones the leaf completes go
  to `leaf()`; a local or a property assigned before a later call is told before it (the leaf-only domain reads it after
  the call); the root of a split statement is left to `splitLeaf()`, nested ones are told inner first; one in an arm
  only on the paths taking it (the leaf-only domain on every path); a loop condition's on each run, a `for` step's
  (which the leaf-only domain never sees); a call to `called()` before or after an assignment as written, a call of a
  statement that is not split never; inside a try with a throwing position between two assignments, the catch sees the
  first taken and not the second (the leaf-only domain neither). No mark `again:` (an assignment told twice) anywhere.

Measured in [statement-order-differential.md](statement-order-differential.md#5-per-position-domain-hooks).

### An abstract method joins its implementations (2026-12-12)

T5 of phpstan-nette's `closed-project-audit.md`, the design of 2026-12-11 in [follow-ups.md](follow-ups.md); the
owner's ruling (2026-12-12, "I agree with you"): yes for closed projects, no for open ones, as the subclass-evidence
table for components rules (phpstan-nette's `design-rulings.md`, 2026-12-08: closed = lax, open = strict).

- **What is followed.** A call the composer dispatches to an abstract method (of an abstract class or an interface) on
  the traced object (`$this->m()`, `static::m()` of an abstract entry class) or on a receiver whose class it knows (an
  interface or abstract class the domain types, `TraceHooks::receiverClass()`), in a `closed` project, runs the
  implementation of each concrete subclass `Finality::hierarchyOf()` lists (`getConcreteSubclasses()`: production
  subclasses, hand-written test doubles when test doubles count, anonymous classes and enums included), each
  resolved by reflection from the subclass (`getNativeReflection()->getMethod()`: an inherited implementation, a
  trait's, an override deeper down) and dispatched as on an object of that class (the frame's entry class is the
  subclass: `$this->x()` and `static::` inside it dispatch as in that subclass; for the traced object `$this` stays
  the traced object). The paths of the implementations join. Example (`Fixtures/Implementations/App/Shape.php`):
  `Shape::run()` = `mark('start'); $this->draw(); mark('end');`, `draw()` abstract, `Circle`, `Square` and `Triangle`
  (below the abstract `Polygon`) implement it: the trace marks `start, end` and `circle`, `circleDetail` (Circle's
  `draw()` calls `$this->detail()`, resolved on Circle), `square`, `triangle`, each possible; before, `start, end`
  only.
- **What joins "opaque"** (the call as it was followed before: on the traced object running nothing, then the hooks'
  `mayOverride()` arm; on another receiver an opaque call of reason `unreadable`, `declaresNever()`/`terminates()`
  ending it as before): a concrete subclass PHPStan does not reflect or whose implementation is still abstract (an
  anonymous class is never reflected by name), and, when test doubles count (`HierarchyAnswer::countsTests()`), a
  generated double or an unknown double of the class (`getDoubles()`, `getUnknownDoubles()`: their implementation is
  no code of the project). Without one, the call is not asked `mayOverride()` again: every object the receiver can be
  runs one of the joined implementations.
- **Followed as before**: in an `open` project (the strict reading: a subclass outside the scanned code is not read,
  `Finality::isClosedProject()`), without a `Finality` (`Composer::followImplementations()` not called, the default),
  where the hierarchy does not answer (`hierarchyOf()` null: a class not declared once in the scanned set, vendor),
  where no concrete subclass is known, and past `Composer::MAX_IMPLEMENTATIONS` (16) concrete subclasses. A model of the
  method (`TraceHooks::models()`) still wins on another receiver; on the traced object the order is as before (the
  join replaces the run of nothing). A non-abstract method that a subclass may override is unchanged: it runs its own
  body and `TraceHooks::mayOverride()` decides the override's arm (phpstan-nette's `HierarchyOverrides` from
  `Finality::ofMethod()`).
- **Dependencies.** The answer is asked from the trace's entry class's file (the receiver's for a free trace), so the
  counting of test doubles follows the asking code as `Finality` does; its value dependency
  (`Finality::dependency()`, key `lowercase class` + `Finality::TESTS` when test code counts) is recorded once per
  class and handed by `Composer::getValueDependencies()`, beside `getReadFiles()` (which lists every implementation
  entered). A dependent records both: adding or removing an implementation moves the hierarchy digest of the class
  (and of its other ancestors), editing an implementation's body moves a read file.
- **Opt-in.** A dependent calls `Composer::followImplementations($finality)` and records `getValueDependencies()`;
  until it does, nothing changes for it.
- **Tests**: `Compose\ImplementationsTest` (fixtures `Fixtures/Implementations`): the join with the marks, bodies
  entered and dependency; open project and no hierarchy as before; a non-abstract overridden method keeps its body;
  one implementation runs for certain, possibly only with a counted generated double; an interface-typed receiver
  joins its implementations (the open project: one opaque call); past the cap as before; adding an implementation
  (excluded from the scanned set, then included) moves the dependency's value and the join, removing it moves both
  back. Measured in [composer-flow-differential.md](composer-flow-differential.md#4-an-abstract-method-joins-its-implementations).

### Step 8: strong updates and `$this`'s fields (2026-12-12)

Decision 6.6 (B2, B3, B6); the owner (2026-12-12): "Up to you, we might do it now". Soundness over precision: a store
replaces only where it certainly writes the one place it names; every other store adds, as before.

- **A field store replaces** (`$o->f = $v`, `Values::assignment()` with the composer's reflection,
  `PathState::withFieldReplaced()`) when all hold: the assignment is a plain `=` of a property named by an identifier
  (not `??=`, an operator assignment, `=&`, an element of the property, a dynamic name); the receiver is one id on the
  path; that id is the traced object (`ValueId::ENTRY`, in a frame with `$this`) or an allocation whose `new` ran once
  on the path (marked `once`, never `many`); no code the trace does not read was handed the object (not `escaped`);
  and the property is declared on the object's class, non-static, without hooks, the class declaring no `__set()`.
  What it stores is the value as an assignment stores it (`Values::stored()`: an object the trace does not know where
  the value may be one; nothing traced where it can hold none).
- **A field store adds** (as before) everywhere else: a receiver of two or more ids (two objects, or one `new` on two
  paths joined), an allocation whose `new` ran again on the path (a loop, a body entered again: `many`), a clone (its
  id is every clone the statement makes), a domain's object, a magic `__set()` class, a hooked or undeclared property,
  an escaped object. A static property and `unset()` keep what they kept before (nothing, and what the field held).
- **The traced object's fields are kept by the core** (B6): a store into `$this->f` and a promoted constructor
  parameter write `ValueId::ENTRY`'s field, so a read later in the trace (in the same body, in another method of the
  object it enters, in a trait's method, in a closure bound to it that runs) answers what was stored. A body entered
  from outside starts from the state its driver hands: the core adds nothing for fields not written on the path (a
  field read before any write is what the domain answers, `TraceHooks::value()`), so "a method entered from outside
  starts from no state" stays the driver's rule.
- **A field the domain names** (2026-12-12, coordinator's default, owner to confirm): a field of the traced object
  whose read the domain answers (`TraceHooks::value()` names objects for `$this->f`, such as phpstan-nette's renderer's
  own template, `'own'`, and an engine property) is the domain's, as it was before step 8: the core keeps nothing
  stored into it (the stored objects are handed out, `escaped`, as into any place it keeps nothing for) and its read
  answers the domain's value alone (`Values::isNamed()`). Keeping both answered two names for one object at every
  read, the domain's and the stored one, which phpstan-nette's Latte domain takes for either of two template objects:
  every variable a constructor assigned through the property was possibly undefined at the render, and an engine held
  in a property lost its filters and the variables of its renders. A domain names a field the same way on every path
  (phpstan-nette's answers read the code, not the path), so the store and the read agree; a promoted constructor
  parameter is still written into the field, which no read of a named field answers.
- **Constructor-written fields at an entry** (the open question of 2026-12-12, answered with phpstan-nette's evidence):
  the core hands a body entered from outside nothing; a driver wanting the constructor's fields runs the constructor
  on the path first, as phpstan-nette's drivers do for every way in (`Lifecycle::constructed()`, before a control's
  render methods, a presenter's lifecycle, every public method of another class). What other ways into the object may
  have written in between (another public method, code the object was handed to) is the domain's to account for:
  phpstan-nette's Latte domain joins what a method no lifecycle path calls registers on the renderer's template as
  possible (`withExternal()`), and a template stored into a field the domain does not name is open from the store on
  (`OPEN_STORED`); its component and forms domains answer no field read (their value() names children and rules only),
  so a field there answers only what the path stored. Handing the constructor's fields to every entry without running
  it would claim them where a path never ran the constructor's code the driver reads.
- **Escape.** An object is marked `escaped` (`Values::handedOut()`), with every object it reaches through fields, when
  code the trace does not read may keep it: it is handed to an opaque call (`opaque()`: a call not read, an
  overridable method's arm, an unbound callable) or a closure that is not read, exposed to an included file's scope, a
  reference is taken to one of its fields (`$r = &$o->f`, `$o->f = &$x`), the traced object's abstract method runs an
  implementation the trace does not read, or it is stored where the trace keeps nothing (a static property, a field of
  an object whose fields are not kept or that escaped, a `global` or `static` variable). No later store into an
  escaped object replaces what its field held: that code may keep the object and store into it at any later point.
  What such code stores stays the domain's to say (`TraceHooks::opaqueCall()`), as before step 8: the core answers
  for its fields what the trace saw stored, never fewer values than the union of before. A read of an escaped
  object's field answering `ValueId::UNKNOWN` as well was tried and not kept: it opened 9 of phpstan-nette's form
  shapes whose domain models every call that can add to them (its unread vendor calls on controls reach the whole
  form through the parent links). A modelled call (`TraceHooks::models()`) is the domain's statement and does not
  escape.
- **Reference groups** (B3): beside the possible group (`"\0ref:"` locals, united at joins), a reference group certain
  on every path is kept under a `PathState::MUST` local, which joins and a loop's fixpoint intersect; an assignment to
  a variable replaces what its certain aliases hold and adds to its possible ones.
- **Marks.** The object marks live in the heap under `Values::OBJECTS` (a key no object has), so joins and the loop's
  carried state unite them like fields: a mark of one path survives the join, `once` beside `many` is `many`.
- **Not changed.** Array elements (a literal key was already replaced, `ArrayLocals`), static properties, a domain's
  value of a read (always united in; of a field of the traced object the domain names, the only answer), a dependent
  writing fields itself (`withField()` unites).

Fixtures (`Fixtures/Soundness/Fields.php`, `AbstractFields.php`, `HookedFields.php`, `SoundnessTest`): each rule that
replaces has one, and each place it must not replace has one whose old union is kept: two names for one object
(replaced: one object), either of two objects, a loop creating objects, a loop writing each of two objects, a loop swapping two fields (the loop joins the heap it enters with each run's,
so it ends), a callee
the trace does not read, then a store (`SplObjectStorage::attach()`, a method it cannot read, an abstract method
without a read implementation, `array_map()` with a closure: the store adds, each fixture checked to answer only the
later store without the escape), a read before any write, a trait's method and a closure that runs
(replaced), a clone, `__set()`, a set hook (PHP 8.4), `unset()`, a reference to the field, a static property, an
object stored into a static property then a call the trace does not read, a reference certain, possible, or made in
a loop, a field the domain names (its value alone; an object stored into it escapes). Measured in [composer-flow-differential.md](composer-flow-differential.md#5-strong-updates-and-thiss-fields).
