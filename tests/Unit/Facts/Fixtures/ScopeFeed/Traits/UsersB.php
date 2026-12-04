<?php declare(strict_types = 1);

namespace TraitContextsB;

trait Runs
{

	public function run(): void
	{
		$x = 1;
		$this->make($x);
		echo $x;
	}

}

final class Ending
{

	use Runs;

	/**
	 * @param-out string $x
	 */
	private function make(?int &$x): void
	{
		$x = 'a';
	}

}

final class Returning
{

	use Runs;

	private function make(int $x): void
	{
	}

}
