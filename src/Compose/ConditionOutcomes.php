<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

use PhpParser\Node\Expr;

/**
 * Implemented by TraceHooks that learn from the outcome a condition had on a path. The composer hands it each condition
 * code is entered on, after the condition was evaluated on the path: an if, elseif or else arm, a switch case and a
 * match arm (`$subject == $case`, `$subject === $condition`), a while or for loop's body and the code after the loop
 * when the body did not run (the composer evaluates a loop's condition once, before the loop), a ternary's arms, the
 * right operand of `&&`, `||` (`$left`), `??` and `??=` (`!isset($left)`; for an element or a property of what may be
 * an object `!isset($left) || $left === null`, as its test may hold and its read give null), the paths after
 * `assert($condition)`; so the rest of a body after `if (!$c) { return; }` is entered on `$c`. The test PHP makes of
 * each element or property a place `isset()`, `empty()`, `??` or `??=` reaches through (`offsetExists()`, `__isset()`,
 * a get hook) is told as `isset($container[$key])` or `isset($object->property)`, the read after it (`offsetGet()`,
 * `__get()`) and the containers past it running only where it holds. The core splits what is certain: `!$c` is `$c` with
 * the other outcome; `$a && $b` true is both true, false is `$a` false or `$a` true and `$b` false, each a path of its
 * own (`||` the other way round, `isset($a, $b)` as `isset($a) && isset($b)`; past AssumedOutcomes::MAX_SPLIT paths
 * the condition comes whole); a comparison with `true` or `false` is the operand's own outcome where that is exact.
 * Every other condition comes whole, as written (an assignment, a call), its side effects already run. The outcome is
 * the value the condition had when it was evaluated: what a domain learns from it holds until the path changes what
 * decides it.
 */
interface ConditionOutcomes
{

	/**
	 * The path entering code on the outcome of the condition (true: it evaluated truthy) with what the domain learns
	 * from it, the path unchanged when it learns nothing, or null when the outcome cannot hold on the path, which then
	 * does not enter that code.
	 */
	public function assume(Expr $condition, bool $outcome, Frame $frame, PathState $state): ?PathState;

}
