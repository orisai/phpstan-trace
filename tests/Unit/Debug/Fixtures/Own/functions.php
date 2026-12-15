<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own;

function narrowQuery(QueryBuilder $qb): void
{
	$qb->where('function');
}
