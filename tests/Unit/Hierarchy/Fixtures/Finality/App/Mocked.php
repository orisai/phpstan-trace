<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App;

class Mocked
{

	public function helper(): void
	{
	}

	final public function sealed(): void
	{
	}

	private function own(): void
	{
	}

}
