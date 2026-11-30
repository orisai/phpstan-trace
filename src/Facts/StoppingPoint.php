<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;

// A way a body ends: its end, a return (an arrow function's expression), a throw or exit, and at the scope tier a call
// that never returns. A throw names how surely a catch of the body takes it (by the thrown class's name only at the
// syntax tier).
final class StoppingPoint
{

	public const END = 'end';

	public const RETURN = 'return';

	public const THROW = 'throw';

	public const EXIT = 'exit';

	public const NEVER_CALL = 'neverCall';

	private string $kind;

	private Node $node;

	private int $caught;

	private int $runs;

	/** @var list<int> */
	private array $positions;

	/**
	 * @param list<int> $positions where the flow it is of stops there
	 */
	public function __construct(string $kind, Node $node, int $caught, int $runs, array $positions = [])
	{
		$this->kind = $kind;
		$this->node = $node;
		$this->caught = $caught;
		$this->runs = $runs;
		$this->positions = $positions;
	}

	public function getKind(): string
	{
		return $this->kind;
	}

	public function getNode(): Node
	{
		return $this->node;
	}

	public function getCaught(): int
	{
		return $this->caught;
	}

	// NEVER when no path from the body's entry reaches it.
	public function getRuns(): int
	{
		return $this->runs;
	}

	/**
	 * @return list<int>
	 *
	 * @internal
	 */
	public function getPositions(): array
	{
		return $this->positions;
	}

}
