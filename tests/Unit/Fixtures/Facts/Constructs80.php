<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Facts;

use Exception;

final class Constructs80
{

	public function __construct(private readonly int $a)
	{
	}

	public function matched($a, $b, $c)
	{
		return match ($a) {
			1 => $b,
			default => $c,
		};
	}

	public function nullsafe($a, $c, $d)
	{
		$a?->b;
		$c?->m($d);
	}

	public function thrown($y)
	{
		$x = $y ?? throw new Exception();
	}

	public function firstClassCallables($o)
	{
		strlen(...);
		extract(...);
		$o->m(...);
	}

}

enum Suit
{

	case Hearts;

	public function label(): string
	{
		$x = 'h';

		return $x;
	}

}
