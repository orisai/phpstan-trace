<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

/**
 * A domain state that asks for every way into a loop body: it runs again until its entry covers what a run leaves for
 * the next one.
 */
interface ConvergingState extends DomainState
{

	/** True when joining the other state into this one changes nothing. */
	public function covers(DomainState $other): bool;

}
