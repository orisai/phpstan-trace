<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

final class HookedFields
{

	public function aHookedProperty(): void
	{
		$box = new HookedBox(new Traced());
		$box->value = new First(new Traced());
		$box->value = new Second(new Traced());
		mark('value', $box->value);
	}

}
