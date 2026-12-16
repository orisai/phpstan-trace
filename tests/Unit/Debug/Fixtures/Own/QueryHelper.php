<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own;

use function func_get_args;

final class QueryHelper
{

	public static function narrow(QueryBuilder $qb): void
	{
		$qb->where('helper');
	}

	/**
	 * @return list<mixed>
	 */
	public static function narrowAll(QueryBuilder $qb): array
	{
		$qb->where('helper');

		return func_get_args();
	}

}
