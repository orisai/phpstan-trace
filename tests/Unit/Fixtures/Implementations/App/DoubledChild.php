<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Implementations\App;

final class DoubledChild extends Doubled
{

	protected function only(): void
	{
		mark('only');
	}

}
