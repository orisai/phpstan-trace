<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

// One effect that may have given a variable the value it has at a point: a write, an update, an unset, a bind, a
// may-write, a write through an offset or property that defined an undefined variable, or the body's entry leaving it
// undefined (no effect).
final class ReachingWrite
{

	private ?VariableEffect $effect;

	private int $tier;

	public function __construct(?VariableEffect $effect, int $tier)
	{
		$this->effect = $effect;
		$this->tier = $tier;
	}

	public function getEffect(): ?VariableEffect
	{
		return $this->effect;
	}

	public function isUndefined(): bool
	{
		return $this->effect === null;
	}

	// CERTAIN when it is the only write reaching the point; POSSIBLE otherwise.
	public function getTier(): int
	{
		return $this->tier;
	}

}
