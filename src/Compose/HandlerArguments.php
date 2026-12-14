<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;

/**
 * The arguments an event hands each handler held in its property, where they differ by handler (a framework giving a
 * parameter its object by the parameter's declared type).
 */
interface HandlerArguments
{

	/**
	 * @param MethodCall|NullsafeMethodCall $event
	 * @return list<Arg>|null the same nodes for the same handler; null hands it the event call's own arguments
	 */
	public function of(CallableTarget $handler, $event, Frame $frame): ?array;

}
