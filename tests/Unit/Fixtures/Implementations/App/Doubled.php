<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Implementations\App;

abstract class Doubled
{

	public function run(): void
	{
		$this->only();
	}

	abstract protected function only(): void;

}
