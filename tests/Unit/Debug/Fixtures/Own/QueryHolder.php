<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own;

final class QueryHolder
{

	public QueryBuilder $query;

	public function run(): void
	{
		$this->query->where('held');
	}

}
