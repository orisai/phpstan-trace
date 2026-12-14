<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

use PhpParser\Node\Expr;
use PHPStan\Type\Type;

/**
 * PHPStan's type of an expression of a body the trace reads, at its place in the body.
 */
interface ExpressionTypes
{

	/**
	 * @param list<string> $readSet gets the files the type depends on
	 */
	public function typeOf(Expr $expr, Frame $frame, array &$readSet): Type;

}
