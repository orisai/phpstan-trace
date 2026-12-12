<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

trait FillsValue
{

	private function fill(): void
	{
		$this->value = new Second(new Traced());
	}

}
