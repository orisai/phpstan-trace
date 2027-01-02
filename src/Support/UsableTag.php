<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

/**
 * A tag its package can tell nothing uses, although it is right where it stands. When to ask is the package's.
 */
interface UsableTag extends PackageTag
{

	/**
	 * @param string $reason why nothing uses it, e.g. `no code calls the method`
	 */
	public function unused(string $operands, string $reason): TagViolation;

}
