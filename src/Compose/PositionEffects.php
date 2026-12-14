<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

use OriPhpstan\Trace\Ir\Leaf;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\CallLike;

/**
 * Implemented by TraceHooks that read a statement's effects where PHP runs them. A statement whose leaf is not split
 * (Leaf::isSplit(): its assignments come last, after every call) goes to TraceHooks::leaf() as for any domain, every one
 * of its assignments in Leaf::getAssignments(). A split statement is told position by position on the paths running
 * each: every call written in it to called(), every assignment but the leaf's own to assigned(), and then, in place of
 * leaf(), the statement to splitLeaf(), the assignments left to it exactly Leaf::getCompleted(); an assignment told to
 * assigned() is never left to splitLeaf(). What the domain takes at a position it does not read again in splitLeaf().
 * An assignment with no leaf (a `for` loop's step, a `switch` case's condition) goes to assigned() only.
 */
interface PositionEffects
{

	/**
	 * An assignment where it completes: after its value and the fetches of its place, on the state before the core
	 * writes the place (as leaf() sees the assignments it completes); the operands after it see what the domain made of
	 * it.
	 *
	 * @param Assign|AssignRef|AssignOp $assignment
	 */
	public function assigned(Expr $assignment, Frame $frame, PathState $state): PathState;

	/**
	 * A call written in a split statement where it is made: after its operands and TraceHooks::beforeCall(), before
	 * the call runs. Not the calls PHP makes by itself (offsetGet(), __toString(), a magic accessor) nor those of a
	 * closure the statement creates.
	 */
	public function called(CallLike $call, Frame $frame, PathState $state): PathState;

	/**
	 * A split statement at its end, in place of TraceHooks::leaf(): the assignments left to it are
	 * Leaf::getCompleted().
	 */
	public function splitLeaf(Leaf $leaf, Frame $frame, PathState $state): PathState;

}
