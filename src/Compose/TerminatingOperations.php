<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

use OriPhpstan\Trace\Facts\ThrownClass;
use PhpParser\Node\Expr;

/**
 * Implemented by TraceHooks that know an operation of a statement never completes on a path: a clone (`clone $o`, PHP
 * 8.5's `clone($o, [...])`) or an include that always throws. The path leaves the statement by a throw of the class
 * before the statement runs (the statement throws nothing else on it), and a catch of the body that takes it continues
 * there (by PHPStan's classes: a catch of the class or of a parent takes it; one of a subclass does not take a class
 * thrown exactly and may take one thrown with its subclasses; one of an unrelated class does not). The facts'
 * counterpart is a CallEffect::throwing() given with the assumptions.
 */
interface TerminatingOperations
{

	/**
	 * The classes of the exception the operation always throws on the path (several: a path for each), null when it may
	 * complete. A class given by its name is thrown exactly (`new X`); ThrownClass::orSubclass() one that may be a
	 * subclass.
	 *
	 * @return non-empty-list<string|ThrownClass>|null
	 */
	public function throwsAt(Expr $operation, Frame $frame, PathState $state): ?array;

}
