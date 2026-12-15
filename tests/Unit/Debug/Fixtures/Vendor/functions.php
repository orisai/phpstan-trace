<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor;

use Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own\QueryBuilder;

function makeQuery(): QueryBuilder
{
	return new QueryBuilder();
}

function makeAnything(): object
{
	return new QueryBuilder();
}
