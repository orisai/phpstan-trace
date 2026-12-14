<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

use OriPhpstan\Trace\Ir\Leaf;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\CallLike;

/**
 * Implemented by TraceHooks that read a statement's effects where PHP runs them: a split statement (Leaf::isSplit()) is
 * told position by position on the paths running each, a statement not split goes to TraceHooks::leaf() whole.
 */
interface PositionEffects
{

	/**
	 * An assignment where it completes: after its value and the fetches of its place, on the state before the core
	 * writes the place.
	 *
	 * @param Assign|AssignRef|AssignOp $assignment
	 * @return PathState the path the operands after the assignment see
	 */
	public function assigned(Expr $assignment, Frame $frame, PathState $state): PathState;

	/**
	 * A call written in a split statement, after its operands and TraceHooks::beforeCall(), before it runs; not a call
	 * PHP makes by itself (offsetGet(), __toString(), a magic accessor) nor one of a closure the statement creates.
	 */
	public function called(CallLike $call, Frame $frame, PathState $state): PathState;

	/**
	 * A split statement at its end, in place of TraceHooks::leaf(): the assignments left to it are Leaf::getCompleted().
	 */
	public function splitLeaf(Leaf $leaf, Frame $frame, PathState $state): PathState;

}
