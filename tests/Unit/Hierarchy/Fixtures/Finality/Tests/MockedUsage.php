<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\Tests;

use Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App\Mocked;

final class MockedUsage
{

	/**
	 * @param object $case
	 */
	public function make($case): void
	{
		$case->createMock(Mocked::class);
	}

}
