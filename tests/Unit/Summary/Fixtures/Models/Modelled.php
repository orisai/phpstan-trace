<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Summary\Fixtures\Models;

class Modelled
{

	public function run(): void
	{
	}

	public function stop(): void
	{
	}

}

final class Overriding extends Modelled
{

	public function run(): void
	{
	}

	public function stop(): void
	{
	}

}
