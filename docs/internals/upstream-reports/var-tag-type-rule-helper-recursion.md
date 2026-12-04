Maintainer documentation; the user-facing guide is ../../../README.md. A report for the owner to post as a
phpstan/phpstan issue: the title below, then everything under "Body" as the issue text.

# Title

Unbounded recursion in `VarTagTypeRuleHelper::isValidSuperType()` on a recursive type alias with `reportWrongPhpDocTypeInVarTag`

# Body

### PHPStan version

2.4.0 (the released `phpstan.phar`, sha256 `1c11abdb3f030d51decea6c533be6d1f7145c672a06bb1213e466857c2a57b76`),
PHP 8.4. No bleeding edge.

### Minimal reproduction

An empty directory holding `phpstan.phar` and these two files.

`test.php`:

```php
<?php declare(strict_types = 1);

/**
 * @phpstan-type R list<list<R>>
 */
final class Holder
{

	/**
	 * @param R $r
	 */
	public function f(array $r): void
	{
		/** @var R $y */
		$y = $r;
	}

}
```

`phpstan.neon`:

```neon
parameters:
	level: 2
	reportWrongPhpDocTypeInVarTag: true
	reportAnyTypeWideningInVarTag: false
	paths:
		- test.php
```

(`reportAnyTypeWideningInVarTag: false` is the default, written out because it matters.)

Command:

```sh
timeout 120 php -d memory_limit=1G phpstan.phar analyse -c phpstan.neon --no-progress --debug
```

### Observed

```
test.php
PHP Fatal error:  Allowed memory size of 1073741824 bytes exhausted (tried to allocate 2097152 bytes) in phar://phpstan.phar/src/Type/IntersectionType.php on line 284
PHPStan process crashed because it reached configured PHP memory limit: 1G
```

After about 23 seconds. Each of these ends with `[OK] No errors` in about 2 seconds instead:
- `level: 1` (the rule, `WrongVariableNameInVarTagRule`, is not registered);
- `reportWrongPhpDocTypeInVarTag: false` (the PHPDoc type of the expression is not compared);
- `reportAnyTypeWideningInVarTag: true` (`isValidSuperType()` returns before descending).

### Expected

The analysis ends; `R` is a valid `@var` type of an `R` value, no error is expected.

### Where it recurses

Stack printed from a `SIGALRM` handler (`pcntl_alarm(8)` in an `auto_prepend_file`, `memory_limit=4G`): 312,750
frames, of which 312,710 are the same line. Innermost frames first, the repeating frame collapsed:

```
#0      IntersectionType::intersectOperands()                          src/Type/IntersectionType.php:1563
#1      IntersectionType->intersectTypes()                             src/Type/IntersectionType.php:744
#2      IntersectionType->getIterableValueType()                       src/Type/Traits/DelegatingTypeTrait.php:170
#3      RecursiveType->getIterableValueType()                          src/Rules/PhpDoc/VarTagTypeRuleHelper.php:193
        ... VarTagTypeRuleHelper->isValidSuperType() at :198, 312,710 times ...
        VarTagTypeRuleHelper->isValidSuperType()                       src/Rules/PhpDoc/VarTagTypeRuleHelper.php:169
        VarTagTypeRuleHelper->isValidSuperTypeOfExpr()                 src/Rules/PhpDoc/VarTagTypeRuleHelper.php:120
        VarTagTypeRuleHelper->checkExprType()                          src/Rules/PhpDoc/VarTagTypeRuleHelper.php:80
        VarTagTypeRuleHelper->checkVarType()                           src/Rules/PhpDoc/WrongVariableNameInVarTagRule.php:140
        WrongVariableNameInVarTagRule->processAssign()                 src/Rules/PhpDoc/WrongVariableNameInVarTagRule.php:219
        WrongVariableNameInVarTagRule->processExpression()             src/Rules/PhpDoc/WrongVariableNameInVarTagRule.php:80
        WrongVariableNameInVarTagRule->processNode()                   src/Analyser/FileAnalyserCallback.php:168
```

Without `reportAnyTypeWideningInVarTag`, `isValidSuperType()` descends into the iterable value types of both the
expression's type and the `@var` type while both are iterable, with a `$depth` parameter that is only counted, never
bounded. Its stop, `$type->equals($innerType) || $varTagType->equals($innerVarTagType)`, catches a type whose value
type is itself, but not a cycle of length two: `R` → `list<R>` → `R` → … never equals its own direct value type, so
the descent alternates forever. The second comparison (the PHPDoc type of `$r`, reached through
`reportWrongPhpDocTypeInVarTag`) is the one that loops; the native type `array` ends after one step. A bound on
`$depth`, or comparing against every type already visited on the descent, would end it.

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
TRACE_AFTER=8 php -d memory_limit=4G -d auto_prepend_file=trace-on-alarm.php phpstan.phar analyse -c phpstan.neon --no-progress --debug
```

</details>
