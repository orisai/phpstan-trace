<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;

/**
 * One effect that may have given a variable its value at a point: a write, update, unset, bind or may-write, a write
 * through that defined it (with throughs, one that modified it too), an operation assumed to write it, or the entry.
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
