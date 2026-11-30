<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

// What the scope tier knows of one argument of a call: whether the callee reads it (a by-value parameter reads, a
// by-reference one that creates the variable does not) and writes it (a by-reference parameter: CERTAIN where the callee
// promises an out type, through `@param-out`, a parameter-out extension or PHPStan's own model, POSSIBLE otherwise;
// a by-value parameter: NEVER).
final class ArgumentScope
{

	private int $read;

	private int $write;

	private bool $outType;

	public function __construct(int $read, int $write, bool $outType)
	{
		$this->read = $read;
		$this->write = $write;
		$this->outType = $outType;
	}

	public function getRead(): int
	{
		return $this->read;
	}

	public function getWrite(): int
	{
		return $this->write;
	}

	// Whether the write's type is promised (an out type or an extension's), not only the parameter's declared type.
	public function hasOutType(): bool
	{
		return $this->outType;
	}

	public function join(self $other): self
	{
		return new self(
			Tier::join($this->read, $other->read),
			Tier::join($this->write, $other->write),
			$this->outType && $other->outType,
		);
	}

	public function key(): string
	{
		return $this->read . $this->write . ($this->outType ? 'o' : '-');
	}

}
