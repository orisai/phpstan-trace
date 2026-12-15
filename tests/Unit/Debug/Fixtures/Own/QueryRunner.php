<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own;

use Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor\BaseFactory;

final class QueryRunner extends BaseFactory
{

	public function run(): QueryBuilder
	{
		return $this->create();
	}

}
