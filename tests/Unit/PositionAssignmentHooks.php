<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit;

use OriPhpstan\Trace\Compose\ConditionOutcomes;
use OriPhpstan\Trace\Compose\Frame;
use OriPhpstan\Trace\Compose\PathState;
use OriPhpstan\Trace\Compose\PositionEffects;
use OriPhpstan\Trace\Compose\TerminatingOperations;
use OriPhpstan\Trace\Compose\TraceHooks;
use OriPhpstan\Trace\Ir\Leaf;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use function assert;

/**
 * A domain reading a statement's assignments and calls where they run (PositionEffects): a call of render() in a split
 * statement is marked `render:after <marks>` and `rendered`, every call told is counted.
 */
final class PositionAssignmentHooks implements TraceHooks, TerminatingOperations, ConditionOutcomes, PositionEffects
{

	use AssignmentMarks;

	public function assigned(Expr $assignment, Frame $frame, PathState $state): PathState
	{
		$this->counted('assigned');

		return $this->applied('at', [$assignment], $state);
	}

	public function called(CallLike $call, Frame $frame, PathState $state): PathState
	{
		$this->counted('called');
		if (
			!$call instanceof MethodCall
			|| !$call->name instanceof Identifier
			|| $call->name->toString() !== 'render'
		) {
			return $state;
		}

		$domain = $state->getDomain();
		assert($domain instanceof MarkState);

		return $state->withDomain($domain->with('render:after ' . self::plain($domain))->with('rendered'));
	}

	public function splitLeaf(Leaf $leaf, Frame $frame, PathState $state): PathState
	{
		$this->counted('splitLeaf');

		return $this->inner->leaf(
			$leaf->getStmt(),
			$frame,
			self::ended($this->applied('split', $leaf->getCompleted(), $state)),
		);
	}

}
