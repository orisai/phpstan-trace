<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Implementations\App;

abstract class Shape
{

	public function run(): void
	{
		mark('start');
		$this->draw();
		mark('end');
	}

	public function described(): void
	{
		$this->describe();
	}

	public function describe(): void
	{
		mark('shapeDescribe');
	}

	abstract protected function draw(): void;

}
