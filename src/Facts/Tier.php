<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

/** How surely a fact holds where it is stated: on every run reaching its point, on some, or on none the core can see. */
final class Tier
{

	public const CERTAIN = 2;

	public const POSSIBLE = 1;

	public const NEVER = 0;

	private function __construct()
	{
	}

	public static function join(int $a, int $b): int
	{
		return $a === $b ? $a : self::POSSIBLE;
	}

}
