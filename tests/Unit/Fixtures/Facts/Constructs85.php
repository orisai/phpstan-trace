<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Facts;

final class Constructs85
{

	public function cloneWith($a, $v)
	{
		$b = clone($a, ['p' => $v]);
	}

	public function piped($a)
	{
		return $a |> strtoupper(...);
	}

}
