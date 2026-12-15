<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own;

use function OriPhpstan\Trace\Testing\dumpTrace;

$qb = new QueryBuilder();
$qb->select('script');
narrowed($qb);
dumpTrace($qb);
$qb->orderBy('script');
dumpTrace($qb);

function narrowed(QueryBuilder $qb): void
{
	$qb->where('function');
	dumpTrace($qb);
}
