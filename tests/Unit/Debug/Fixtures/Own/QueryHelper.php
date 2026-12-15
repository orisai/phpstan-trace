<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own;

final class QueryHelper
{

	public static function narrow(QueryBuilder $qb): void
	{
		$qb->where('helper');
	}

}
