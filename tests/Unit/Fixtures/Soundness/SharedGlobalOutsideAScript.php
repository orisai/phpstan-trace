<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

final class SharedGlobalOutsideAScript
{

	public function bound(): void
	{
		$traced = new Traced();
		global $traced;
		mark('outside', $traced);
	}

}
