<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor;

use Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own\QueryBuilder;

final class QueryFactory
{

	public function create(): QueryBuilder
	{
		return new QueryBuilder();
	}

	public function again(): self
	{
		return $this;
	}

	public static function make(): QueryBuilder
	{
		return new QueryBuilder();
	}

	public function name(): string
	{
		return 'query';
	}

}
