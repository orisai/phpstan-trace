<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Ir;

use PhpParser\Node\Expr\MethodCall;

/**
 * A method PHP calls on an object by itself (`__toString()`, `count()`, the iterator methods, the `offset*()` methods of
 * an element access), run when the object's class declares it.
 *
 * @internal
 */
final class MagicCall implements Node
{

	private MethodCall $call;

	public function __construct(MethodCall $call)
	{
		$this->call = $call;
	}

	public function getCall(): MethodCall
	{
		return $this->call;
	}

}
