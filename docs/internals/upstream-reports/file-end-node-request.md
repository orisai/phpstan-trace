Maintainer documentation; the user-facing guide is ../../../README.md. A feature request for the owner to post as a
phpstan/phpstan issue: the title below, then everything under "Body" as the issue text.

# Title

A node after the walk of a file's top-level statements (with the final scope)

# Body

### Feature request

Rules and collectors get a node after the body of every function-like has been walked: `ExecutionEndNode` (for the
last statement, with its `StatementResult`) and `FunctionReturnStatementsNode` / `MethodReturnStatementsNode` /
`ClosureReturnStatementsNode` (with the return statements, yields and the final scope). The top-level statements of a
file have no such node. Checked in 2.4.0:
- `FileNode` is delivered before the walk, so it carries no result of it;
- `StatementsHandler::doProcessStmtNodes()` emits `ExecutionEndNode` only when the parent node is a `Function_`,
  `ClassMethod`, `PropertyHookStatementNode` or `Closure` (`$shouldCheckLastStatement`), never for a file;
- `NodeScopeResolver::processFileNodes()` returns after the last statement with no node;
- `CollectedDataNode` arrives once, after the whole analysis, without a scope and not per file.

The request: a node emitted once after a file's top-level statements were walked, for example a `FileEndNode` (or an
`ExecutionEndNode` whose statement is the file's last one) carrying the scope after the last top-level statement and
the statement result (always terminating, exit and throw points), the same as the function-likes get.

### Use case

An extension that follows what a script does at its top level: a template, a configuration file or a bootstrap script
that is included by other code. It builds facts about the file while PHPStan walks it (which variables are defined or
written, which objects are modified, what an `include` hands back) and needs to know when the walk of the file's own
statements is over:
- to finish the file's facts (a fact that is "possible" at some point becomes final only when no later statement can
  change it);
- to read the variables the script leaves defined for its includer, from the final scope;
- to report what the whole script did, once, at the file's end rather than at every statement.

### What extensions must do today

- remember the file's last top-level statement from `FileNode` and treat its callback as the end. The scope handed to
  that callback is the scope before the statement, not after it, and a statement that ends the script early (`return`,
  `exit`, an always-throwing call) is not distinguished from one that falls through;
- or append a marker statement of their own to the parsed file (through a custom parser) and wait for its node;
- or watch `UnreachableStatementNode` to learn that the marker cannot be reached;
- or walk the file again themselves through the internal `NodeScopeResolver::processFileNodes()` /
  `processStmtNodes()`, which are not `@api` and cost a second walk.

A node after the top-level walk, like the function-likes have, would replace all of these with one public signal.
