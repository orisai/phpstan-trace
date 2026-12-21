<?php declare(strict_types = 1);

namespace ScopeWalkFixture;

final class Helper
{

	public function byValue(int $x): int
	{
		return $x;
	}

	/**
	 * @param-out int $x
	 */
	public function byReference(?int &$x): void
	{
		$x = 1;
	}

	public function later(callable $callback): void
	{
	}

}
