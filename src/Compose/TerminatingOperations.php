<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

use PhpParser\Node\Expr;

// Implemented by TraceHooks that know an operation of a statement never completes on a path: a clone (`clone $o`, PHP
// 8.5's `clone($o, [...])`) or an include that always throws. The path leaves the statement by a throw of the class
// before the statement runs, and a catch of the body that takes it continues there (by PHPStan's classes: a catch of
// a parent class takes it, one of an unrelated class does not). The facts' counterpart is a CallEffect::throwing()
// given with the assumptions.
interface TerminatingOperations
{

	// The class of the exception the operation always throws on the path (several: `A|B`, a path for each), null when it
	// may complete.
	public function throwsAt(Expr $operation, Frame $frame, PathState $state): ?string;

}
