<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Implementations\App;

class Square extends Shape
{

	protected function draw(): void
	{
		mark('square');
	}

	public function describe(): void
	{
		mark('squareDescribe');
	}

}
