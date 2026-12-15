<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own;

use Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor\Box;
use function OriPhpstan\Trace\Testing\dumpTrace;

final class Shelving
{

	private Box $shelf;

	public function __construct(Box $shelf)
	{
		$this->shelf = $shelf;
	}

	public function shelved(): void
	{
		$shelf = $this->shelf;
		$shelf->shelve();
		dumpTrace($shelf);
	}

}
