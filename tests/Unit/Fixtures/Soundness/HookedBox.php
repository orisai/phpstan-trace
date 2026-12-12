<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

final class HookedBox
{

	public function __construct(Traced $seed)
	{
	}

	public mixed $value {
		set(mixed $value) {
			$this->value = $value;
		}
	}

}
