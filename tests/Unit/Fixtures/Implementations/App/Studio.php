<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Implementations\App;

use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\Traced;

final class Studio
{

	private Painter $painter;

	public function __construct(Painter $painter)
	{
		$this->painter = $painter;
	}

	public function work(): void
	{
		$this->painter->paint(new Traced());
	}

}
