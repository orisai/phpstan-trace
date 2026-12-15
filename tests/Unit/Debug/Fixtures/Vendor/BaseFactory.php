<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor;

use Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own\QueryBuilder;

abstract class BaseFactory
{

	public function create(): QueryBuilder
	{
		return new QueryBuilder();
	}

}
