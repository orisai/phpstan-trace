<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

use OriPhpstan\Trace\Facts\ThrownClass;
use PhpParser\Node\Expr;

/**
 * Implemented by TraceHooks that know an operation of a statement never completes on a path: a clone (`clone $o`,
 * `clone($o, [...])`) or an include that always throws.
 */
interface TerminatingOperations
{

	/**
	 * The classes of the exception the operation always throws on the path.
	 *
	 * @return non-empty-list<string|ThrownClass>|null a path for each; a class name is thrown exactly (`new X`),
	 *     ThrownClass::orSubclass() may be a subclass; null when the operation may complete
	 */
	public function throwsAt(Expr $operation, Frame $frame, PathState $state): ?array;

}
