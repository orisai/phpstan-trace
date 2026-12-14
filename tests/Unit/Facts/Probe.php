<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use LogicException;
use RuntimeException;
use function array_fill;
use function array_shift;

/** What the generated bodies run: inputs for their conditions, a log of their markers and written tokens. */
final class Probe
{

	/** @var list<string|array{string, string}> */
	public static array $log = [];

	/** @var list<bool> */
	public static array $inputs = [];

	/**
	 * @phpstan-impure
	 */
	public static function c(): bool
	{
		return array_shift(self::$inputs) ?? false;
	}

	public static function n(): int
	{
		return (int) self::c() + 2 * (int) self::c();
	}

	/**
	 * @return list<int>
	 */
	public static function l(): array
	{
		$count = (int) self::c() + (int) self::c();

		return $count === 0 ? [] : array_fill(0, $count, 1);
	}

	public static function o(): ?ProbeObject
	{
		return self::c() ? new ProbeObject() : null;
	}

	public static function t(string $token): string
	{
		self::$log[] = $token;

		return $token;
	}

	/**
	 * @param mixed $variable
	 */
	public static function r(&$variable, string $token): void
	{
		if (self::c()) {
			self::$log[] = $token;
			$variable = $token;
		}
	}

	public static function x(): void
	{
		if (self::c()) {
			throw self::c() ? new RuntimeException() : new LogicException();
		}
	}

}
