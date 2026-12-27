<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support\Fixtures;

final class Rereader
{

	public const Value = Holder::Value . PHP_EOL . \T_STRING;

	public function named(Heir $heir): Heir
	{
		return $heir;
	}

}
