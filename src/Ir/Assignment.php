<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Ir;

use OriPhpstan\Trace\Facts\VariableEffectsBuilder;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Stmt\Expression;

/**
 * An assignment nested in a statement, where it completes: the locals it writes hold the value from there on, for the
 * operands evaluated after it.
 *
 * @internal
 */
final class Assignment implements Node
{

	/** @var Assign|AssignRef|AssignOp */
	private Expr $assignment;

	private ?bool $mayThrow = null;

	/**
	 * @param Assign|AssignRef|AssignOp $assignment
	 */
	public function __construct(Expr $assignment)
	{
		$this->assignment = $assignment;
	}

	/**
	 * @return Assign|AssignRef|AssignOp
	 */
	public function getAssignment(): Expr
	{
		return $this->assignment;
	}

	/** Whether the assignment may throw by itself, as a statement of its own would (VariableEffectsBuilder::cannotThrow()). */
	public function mayThrow(): bool
	{
		return $this->mayThrow ??= !VariableEffectsBuilder::cannotThrow(
			new Expression($this->assignment, $this->assignment->getAttributes()),
		);
	}

}
