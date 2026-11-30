<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

final class ProbeObject
{

	/**
	 * @param mixed $value
	 */
	public function m($value): void
	{
		// Only its arguments matter: they run when the receiver is not null.
	}

}
