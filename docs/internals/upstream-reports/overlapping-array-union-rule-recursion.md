Maintainer documentation; the user-facing guide is ../../../README.md. A report to post as a
phpstan/phpstan issue: the title below, then everything under "Body" as the issue text.
Fixed upstream after 2.4.0, so it is not to be filed; kept as the reproducer.

# Title

Bleeding edge: unbounded recursion in `OverlappingArrayUnionRule::areToldApart()` on a recursive array type

# Body

### PHPStan version

2.4.0 (the released `phpstan.phar`, sha256 `1c11abdb3f030d51decea6c533be6d1f7145c672a06bb1213e466857c2a57b76`),
PHP 8.4. With `bleedingEdge.neon` only.

### Minimal reproduction

An empty directory holding `phpstan.phar` and these two files.

`test.php`:

```php
<?php declare(strict_types = 1);

/** @param __recursive<list<list<__recursion>>> $deep */
function f(array $deep): void
{
	while ($deep !== []) {
		$deep = $deep[0][0] ?? [];
	}
}
```

`phpstan.neon`:

```neon
includes:
	- phar://phpstan.phar/conf/bleedingEdge.neon

parameters:
	level: 0
	paths:
		- test.php
```

Command:

```sh
timeout 120 php -d memory_limit=1G phpstan.phar analyse -c phpstan.neon --no-progress --debug
```

### Observed

```
test.php
PHP Fatal error:  Allowed memory size of 1073741824 bytes exhausted (tried to allocate 2097152 bytes) in phar://phpstan.phar/src/Type/IntersectionType.php on line 201
PHPStan process crashed because it reached configured PHP memory limit: 1G
```

The limit is reached in about 3 seconds at 1G; the file is the first and only one analysed. With
`memory_limit=-1` the process grew to 24 GB of resident memory in 80 seconds and was killed by the kernel (exit 137).
Without `bleedingEdge.neon` the same command reports `[OK] No errors` in about 1.4 seconds.

### Expected

The analysis ends; no error is expected in this code.

### Where it recurses

Stack printed from a `SIGALRM` handler (`pcntl_alarm(4)` in an `auto_prepend_file`, `memory_limit=4G`): 1,396,435
frames, of which 1,396,389 are the same line. Innermost frames first, the repeating frame collapsed:

```
#0      PHPStan\Type\IntersectionType->getArrays()                     src/Type/Traits/DelegatingTypeTrait.php:46
#1      PHPStan\Type\RecursiveType->getArrays()                        src/Type/Combinator/OverlappingArrayUnionRule.php:190
#2      OverlappingArrayUnionRule::getValueArrays()                    src/Type/Combinator/OverlappingArrayUnionRule.php:170
#3      OverlappingArrayUnionRule::areToldApart()                      src/Type/Combinator/OverlappingArrayUnionRule.php:173
        ... the same frame (areToldApart() at :173) 1,396,389 times ...
#1396393 OverlappingArrayUnionRule::areToldApart()                     src/Type/Combinator/OverlappingArrayUnionRule.php:76
#1396394 OverlappingArrayUnionRule->apply()                            src/Type/TypeCombinator.php:513
#1396395 TypeCombinator::doUnion()                                     src/Type/TypeCombinator.php:245
#1396396 TypeCombinator::union()                                       src/Analyser/ExpressionTypeHolder.php:82
#1396397 ExpressionTypeHolder->and()                                   src/Analyser/ScopeOps.php:175
#1396398 ScopeOps::mergeVariableHolders()                              src/Analyser/MutatingScope.php:3541
#1396399 MutatingScope->mergeWithVariableState()                       src/Analyser/MutatingScope.php:3447
#1396400 MutatingScope->mergeWith()                                    src/Analyser/ExprHandler/CoalesceHandler.php:94
#1396401 CoalesceHandler->processExpr()                                src/Analyser/NodeScopeResolver.php:698
         ... AssignHandler, ExpressionHandler, StatementsHandler->processLoopPassStmtNodes(), WhileHandler, FunctionHandler ...
```

`areToldApart()` descends into the value arrays of both operands (`getValueArrays()`) and calls itself on them with no
bound; the value arrays of a recursive array type are again the type itself (`__recursive<list<list<__recursion>>>`
unfolds to arrays whose values unfold to it), so the descent never reaches a kind mismatch or a non-array value and
never ends. The rule is used only under bleeding edge (`TypeCombinator::createUnionRules()`: `OverlappingArrayUnionRule`
when `$bleedingEdge`, `MergedGeneralArrayUnionRule` otherwise). A visited set of the compared pairs (or the
`RecursiveType` assumption stack used by its comparisons) would end it.

<details>
<summary>The handler used to print the stack</summary>

```php
<?php
pcntl_async_signals(true);
pcntl_signal(SIGALRM, static function (): void {
	$frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
	fwrite(STDERR, sprintf("depth %d, memory %d MB\n", count($frames), memory_get_usage() >> 20));
	foreach ($frames as $i => $f) {
		fwrite(STDERR, sprintf("#%d %s%s%s() %s:%s\n", $i, $f['class'] ?? '', $f['type'] ?? '', $f['function'], $f['file'] ?? '', $f['line'] ?? ''));
	}
	exit(3);
});
pcntl_alarm((int) (getenv('TRACE_AFTER') ?: 20));
```

```sh
TRACE_AFTER=4 php -d memory_limit=4G -d auto_prepend_file=trace-on-alarm.php phpstan.phar analyse -c phpstan.neon --no-progress --debug
```

</details>
