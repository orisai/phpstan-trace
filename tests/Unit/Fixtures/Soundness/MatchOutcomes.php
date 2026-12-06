<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

final class MatchOutcomes
{

	public function matchTrue(): void
	{
		$value = match (true) {
			known('a') => $this->ifNotA(),
			default => null,
		};
	}

	private function ifNotA(): void
	{
		if (!known('a')) {
			mark('impossible');
		}

		mark('ran');
	}

}
