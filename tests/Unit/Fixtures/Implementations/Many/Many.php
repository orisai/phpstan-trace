<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Implementations\Many;

abstract class Many
{

	public function run(): void
	{
		$this->each();
	}

	abstract protected function each(): void;

}
