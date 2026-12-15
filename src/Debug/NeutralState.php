<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Debug;

use OriPhpstan\Trace\Compose\DomainState;

/**
 * The state of the neutral trace a dump runs when no domain runs its own: it knows nothing (TraceRecording keeps the
 * history apart).
 *
 * @internal
 */
final class NeutralState implements DomainState
{

	public function joinedWith(DomainState $other, string $reason): DomainState
	{
		return $this;
	}

}
