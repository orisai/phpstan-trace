<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness86;

use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\Traced;
use function array_map;
use function strlen;

final class PartialApplications
{

	public function createdOnly(): void
	{
		$callback = $this->second(1, ?);
		$static = self::first(?, 1);
		$function = strlen(?);
		mark('afterCreating');
	}

	public function theFixedArgumentComesFirst(): void
	{
		$callback = $this->second(1, ?);
		$callback(new Traced());
	}

	public function theFixedArgumentIsHeldAsCreated(): void
	{
		$value = new Traced();
		$callback = $this->second(?, $value);
		$value = null;
		$callback(1);
	}

	public function theRestFollows(): void
	{
		$callback = $this->second(1, ...);
		$callback(new Traced());
	}

	public function theRestAfterANamedArgument(): void
	{
		$callback = $this->second(first: 1, ...);
		$callback(new Traced());
	}

	public function namedPlaceholders(): void
	{
		$callback = $this->second(second: ?, first: ?);
		$callback(new Traced(), 1);
	}

	public function calledByName(): void
	{
		$callback = $this->second(1, ?);
		$callback(second: new Traced());
	}

	/**
	 * @param array<mixed> $values
	 */
	public function calledWithUnpacking(array $values): void
	{
		$callback = $this->second(?, ?);
		$callback(...$values);
	}

	public function invokedInPlace(): void
	{
		self::first(?, 1)(new Traced());
	}

	public function appliedTwice(): void
	{
		$callback = $this->third(?, 1, ?);
		$again = $callback(1, ?);
		$again(new Traced());
	}

	public function ofAClosure(): void
	{
		$closure = function (int $first, $second): void {
			mark('inClosure', $second);
		};
		$callback = $closure(1, ?);
		$callback(new Traced());
	}

	public function ofAnUnknownCallable(callable $callable): void
	{
		$callback = $callable(1, ?);
		$callback(new Traced());
	}

	public function handedToACall(): void
	{
		array_map($this->second(?, new Traced()), [1]);
	}

	/**
	 * @param mixed $first
	 */
	private static function first($first, int $second): void
	{
		mark('first', $first);
	}

	/**
	 * @param mixed $second
	 */
	private function second(int $first, $second): void
	{
		mark('second', $second);
	}

	/**
	 * @param mixed $third
	 */
	private function third(int $first, int $second, $third): void
	{
		mark('third', $third);
	}

}
