<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

/**
 * What a domain knows on one path; joining two paths keeps what both have and lowers what only one has,
 * recording the reason a path lacks it. A state joined with itself stays as it is, without being asked.
 */
interface DomainState
{

	public function joinedWith(self $other, string $reason): self;

}
