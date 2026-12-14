<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

use PhpParser\Node\Expr;

/**
 * Implemented by TraceHooks that learn from the outcome a condition had on a path: the composer hands it each condition
 * code is entered on, after the condition was evaluated on the path.
 */
interface ConditionOutcomes
{

	/**
	 * The path entering code on the outcome of the condition, with what the domain learns from it.
	 *
	 * @param bool $outcome true when the condition evaluated truthy
	 * @return PathState|null the path unchanged when the domain learns nothing; null when the outcome cannot hold on the
	 *     path, which then does not enter that code
	 */
	public function assume(Expr $condition, bool $outcome, Frame $frame, PathState $state): ?PathState;

}
