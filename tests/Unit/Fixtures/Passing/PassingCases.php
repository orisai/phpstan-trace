<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Passing;

use function Tests\OriPhpstan\Trace\Unit\Fixtures\Passing\undeclaredPassing;

class PassingCases
{

	/**
	 * @param mixed $value
	 */
	public function __construct(&$value = null)
	{
	}

	/**
	 * @param array<mixed> $v
	 */
	public function calls(self $known, object $unknown, string $class, callable $callable, array $v): void
	{
		self::byReference($v);
		self::byValue($v);
		self::variadic(1, $v);
		self::mixed(...$v);
		self::byValue(...$v);
		self::mixed($v);
		self::byValue();
		$known->instance($v);
		$unknown->instance($v);
		$known->undeclared($v);
		new self($v);
		new PassingPlain($v);
		new $class($v);
		new static($v);
		$class::byValue($v);
		static::__construct($v);
		PassingMissing::byValue($v);
		$callable($v);
		sort($v);
		count($v);
		undeclaredPassing($v);
		parent::byValue($v);
		$known->{$class}($v);
	}

	/**
	 * @param mixed $value
	 */
	public static function byReference(&$value): void
	{
	}

	/**
	 * @param mixed $value
	 */
	public static function byValue($value = null): void
	{
	}

	/**
	 * @param mixed ...$values
	 */
	public static function variadic(int $first, &...$values): void
	{
	}

	/**
	 * @param mixed $first
	 * @param mixed $second
	 */
	public static function mixed($first, &$second = null): void
	{
	}

	/**
	 * @param mixed $value
	 */
	public function instance(&$value): void
	{
	}

}
