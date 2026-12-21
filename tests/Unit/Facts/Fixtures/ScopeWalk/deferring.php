<?php declare(strict_types = 1);

namespace ScopeWalkFixture;

final class Deferring
{

	public function run(Helper $h): void
	{
		$h->later(static function (int $x) use ($h): int {
			return $h->byValue($x);
		});
	}

}
