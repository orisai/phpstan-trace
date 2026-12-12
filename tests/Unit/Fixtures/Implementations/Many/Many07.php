<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Implementations\Many;

final class Many07 extends Many
{

	protected function each(): void
	{
		mark('many07');
	}

}
