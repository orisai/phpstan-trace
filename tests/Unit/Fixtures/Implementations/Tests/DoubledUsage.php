<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Implementations\Tests;

use Tests\OriPhpstan\Trace\Unit\Fixtures\Implementations\App\Doubled;

final class DoubledUsage
{

	/**
	 * @param object $case
	 */
	public function make($case): void
	{
		$case->createMock(Doubled::class);
	}

}
