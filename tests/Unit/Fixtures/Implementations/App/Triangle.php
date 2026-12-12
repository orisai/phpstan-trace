<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Implementations\App;

final class Triangle extends Polygon
{

	protected function draw(): void
	{
		mark('triangle');
	}

}
