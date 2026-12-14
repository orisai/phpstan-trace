<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use function ltrim;

/**
 * A class of exceptions an operation throws: exactly that class (the code throws `new X`), or that class or any of its
 * subclasses (a class from a type: a declared @throws, PHPStan's type of a thrown expression; an interface or an
 * abstract class is never exact).
 */
final class ThrownClass
{

	private string $name;

	private bool $exact;

	private function __construct(string $name, bool $exact)
	{
		$this->name = ltrim($name, '\\');
		$this->exact = $exact;
	}

	public static function exactly(string $class): self
	{
		return new self($class, true);
	}

	public static function orSubclass(string $class): self
	{
		return new self($class, false);
	}

	/**
	 * @param string|self $class a string is the class exactly
	 */
	public static function of($class): self
	{
		return $class instanceof self ? $class : self::exactly($class);
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function isExact(): bool
	{
		return $this->exact;
	}

	public function withoutExactness(): self
	{
		return $this->exact ? new self($this->name, false) : $this;
	}

	/** `X` exactly, `X+` with its subclasses. */
	public function key(): string
	{
		return $this->name . ($this->exact ? '' : '+');
	}

}
