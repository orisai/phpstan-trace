<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;

/**
 * One effect that may have given a variable the value it has at a point: a write, an update, an unset, a bind, a
 * may-write, a write through an offset or property that defined an undefined variable (or, asked with throughs,
 * modified a defined one), an operation a consumer's assumption says writes it, or the body's entry leaving it
 * undefined (no effect).
 */
final class ReachingWrite
{

	private ?VariableEffect $effect;

	private int $tier;

	private ?Node $assumedAt;

	public function __construct(?VariableEffect $effect, int $tier, ?Node $assumedAt = null)
	{
		$this->effect = $effect;
		$this->tier = $tier;
		$this->assumedAt = $assumedAt;
	}

	public function getEffect(): ?VariableEffect
	{
		return $this->effect;
	}

	/** The call, include or eval an assumption says writes the variable. */
	public function getAssumedAt(): ?Node
	{
		return $this->assumedAt;
	}

	public function isUndefined(): bool
	{
		return $this->effect === null && $this->assumedAt === null;
	}

	/** A write through an offset or property of the variable (`$a[] = 1`). */
	public function isThrough(): bool
	{
		return $this->effect !== null && $this->effect->getKind() === VariableEffect::WRITE_THROUGH;
	}

	/** CERTAIN when it is the only write reaching the point; POSSIBLE otherwise. */
	public function getTier(): int
	{
		return $this->tier;
	}

}
