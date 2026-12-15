<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own;

use Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor\Box;
use function OriPhpstan\Trace\Testing\dumpTrace;

final class ReceiverBuilding
{

	public function mixedProperty(bool $box): void
	{
		$holder = new QueryHolder();
		if ($box) {
			$holder->query = new Box();
		} else {
			$holder->query = new QueryBuilder();
		}

		$holder->run();
		dumpTrace($holder->query);
	}

	public function unknownThis(QueryRunner $runner): void
	{
		$qb = $runner->run();
		dumpTrace($qb);
	}

	public function noArgument(): void
	{
		dumpTrace();
	}

}
