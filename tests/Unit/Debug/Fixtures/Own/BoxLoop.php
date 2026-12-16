<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own;

use Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor\Box;
use function OriPhpstan\Trace\Testing\dumpTrace;

final class BoxLoop
{

	/**
	 * @param list<int> $items
	 */
	public function fillEachRound(array $items): void
	{
		$box = new Box();
		foreach ($items as $item) {
			$box->label('round');
			$box->fill();
		}

		dumpTrace($box);
	}

}
