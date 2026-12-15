<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor;

use ArrayObject;
use function OriPhpstan\Trace\Testing\dumpTrace;

final class VendorBuilding
{

	public function build(): void
	{
		dumpTrace(new ArrayObject());
	}

}
