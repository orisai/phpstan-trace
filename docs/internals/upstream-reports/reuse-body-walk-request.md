Maintainer documentation; the user-facing guide is ../../../README.md. A feature request to post as a
phpstan/phpstan issue: the title below, then everything under "Body" as the issue text.

# Title

Let an extension reuse the walk of a function body PHPStan is analysing

# Body

### Feature request

An extension that follows values through a whole function body (what a method leaves in an object, which branches are
decided, what a call returns there) needs the type of every expression of that body in the scope of its own position.
When it is asked for that while PHPStan is analysing the very same body, it has to walk the body a second time, though
PHPStan has computed, or is about to compute, the same scopes and types.

What exists in 2.4.1:
- `Scope::getType($expr)` in a rule or a collector answers a node of the body the walk has already passed from its
  stored result. A node the walk has not reached is evaluated on demand in the asking scope: the answer is the type at
  the asking position, not at the node's own, and the walk does not keep it.
- The stored results (`ExpressionResultStorage`, `ExpressionResult::getBeforeScope()`) are internal. The scope at an
  earlier node, needed for `filterByTruthyValue()` or a synthetic expression there, cannot be read through any `@api`.
- The storage of a body is released once the callbacks of `MethodReturnStatementsNode` / `FunctionReturnStatementsNode`
  returned, so a question about the body asked later, from another method of the file, finds nothing.
- `NodeScopeResolver::processNodes()` and `processStmtNodes()` are `@api` and let an extension walk a body. Such a walk
  starts with an empty storage, so it reads nothing PHPStan has computed, and PHPStan reads nothing of it.
- Internally a walk is already recorded and handed out later: `RecordingNodeCallback` keeps the node and scope pairs of
  a pass over a loop or closure body, and `NodeScopeResolver::replayRecording()` gives them to the real callback in
  place of another walk. It serves only those, never a whole function body.

What is missing is one of these, in the order of preference:
1. **The walk of a body on request.** An `@api` service taking a class method or function (and the using class for a
   trait's method) and returning its node and scope pairs in walk order with the `StatementResult`. Asked for a body of
   the analysed file before PHPStan has entered it (from `FileNode`, `InClassNode`, `InClassMethodNode` or another
   method), it walks the body into a recording, and PHPStan replays the recording when it gets there. Asked after, it
   returns what was recorded.
2. **The same while the body is being analysed.** For a body an extension declared interest in beforehand, PHPStan
   records the walk first and runs the node callbacks from the recording, so a rule asking in the middle finds the
   whole body. Only a question asked by the recording walk itself, from a return type extension of a call in the body,
   cannot be served in full. It would get the pairs recorded so far and be told that the walk is not finished, so the
   extension can decide whether they suffice.
3. **At least the past.** `@api` access to the scope of a node the current walk has passed, so an extension walks only
   what is left of the body.

Recording costs memory (the scopes of a body stay alive until its callbacks ran), so it should happen only for the
bodies asked for, and the recording should be released with the file.

### Use case

Return type extensions and rules that answer from the flow through a method: the fields a form has after its factory
method added them, the components of a page, the variables a template gets. The question typically comes from the same
class PHPStan is analysing, often from the method itself.

Measured on a large application, about half of the CPU time the extension spent on walking bodies went to bodies PHPStan
was analysing in the same process at that moment.

### What extensions must do today

- walk the body again through `processStmtNodes()`, building the scope around it (`enterClass()`, `enterTrait()`) by
  hand on the internal `MutatingScope`; every expression, and every return type extension asked for it, is evaluated
  twice;
- or collect the scopes from their own node callback and answer only at `MethodReturnStatementsNode`, which is too late
  for a type asked in the middle of the body.
