<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Implementations\App;

final class Circle extends Shape
{

	protected function draw(): void
	{
		mark('circle');
		$this->detail();
	}

	protected function detail(): void
	{
		mark('circleDetail');
	}

}
