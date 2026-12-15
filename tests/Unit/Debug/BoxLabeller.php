<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug;

use OriPhpstan\Trace\Debug\TraceLabeller;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use ReflectionMethod;

/** Labels a fill of a box, twice over: a label two labellers give is shown once. */
final class BoxLabeller implements TraceLabeller
{

	public function label(CallLike $call, ?ReflectionMethod $target): ?string
	{
		if ($target !== null && $target->getName() === 'shelve') {
			return 'puts the box on a shelf';
		}

		return $call instanceof MethodCall && $call->name instanceof Identifier && $call->name->toString() === 'fill'
			? 'fills the box'
			: null;
	}

}
