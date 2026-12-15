<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own;

interface QueryContract
{

	public function apply(QueryBuilder $qb): void;

}
