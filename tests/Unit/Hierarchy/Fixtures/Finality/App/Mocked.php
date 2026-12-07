<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App;

class Mocked
{

	public const NAME = 'mocked';

	private const OWN = 'own';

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
