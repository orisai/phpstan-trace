<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own;

use Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor\QueryFactory;
use function OriPhpstan\Trace\Testing\dumpTrace;

final class ChainedReturns
{

	public function chained(QueryFactory $factory): void
	{
		$again = $factory->again()->again();
		dumpTrace($again);
	}

	public function assignedInside(QueryFactory $factory): void
	{
		$outer = ($inner = $factory->again())->again();
		dumpTrace($inner);
		dumpTrace($outer);
	}

}
