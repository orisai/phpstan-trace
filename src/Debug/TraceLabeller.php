<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Debug;

use PhpParser\Node\Expr\CallLike;
use ReflectionMethod;

/**
 * Public API: what a call does in a domain's words, for dumpTrace(); a service tagged orisai.trace.traceLabeller.
 */
interface TraceLabeller
{

	/**
	 * A one-line label for a call the dumped object took part in.
	 *
	 * @param ReflectionMethod|null $target the method the trace resolved the call to, null when it resolved none
	 * @return string|null null for no label
	 */
	public function label(CallLike $call, ?ReflectionMethod $target): ?string;

}
