<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Summary;

use OriPhpstan\Trace\Compose\ArrayLocals;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use function is_string;

/** The array literals whose items the trace keeps by key, so an object in one stays in its sight. */
final class KeptItems
{

	private function __construct()
	{
	}

	/**
	 * Whether the assignment writes an array literal the trace keeps: to a local kept by key, or destructured at once.
	 *
	 * @param ClassMethod|Function_|Closure|ArrowFunction $body the body evaluating the assignment
	 */
	public static function ofAssignment(Assign $assign, $body): bool
	{
		if (ArrayLocals::literal($assign->expr) === null) {
			return false;
		}

		if (ArrayLocals::targets($assign->var) !== null) {
			return true;
		}

		return $assign->var instanceof Variable
			&& is_string($assign->var->name)
			&& ArrayLocals::isKept($body, $assign->var->name);
	}

}
