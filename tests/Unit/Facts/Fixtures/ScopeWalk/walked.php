<?php declare(strict_types = 1);

namespace ScopeWalkFixture;

final class Walked
{

	public function run(Helper $h, int $x): int
	{
		if (false) {
			$x = 2;
		}

		$h->byValue($x);
		$h->byReference($y);
		$f = function () use ($h): void {
			$h->byReference($z);
		};
		$f();

		return $x + $y;
	}

}

trait Renamed
{

	public function make(Helper $h): void
	{
		$h->byReference($made);
	}

}

final class User
{

	use Renamed {
		make as protected built;
	}

}

function walkedFunction(): int
{
	return 1;
}
