<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Implementations\App;

use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\Traced;

final class Brush implements Painter
{

	public function paint(Traced $traced): void
	{
		mark('brush', $traced);
	}

}
