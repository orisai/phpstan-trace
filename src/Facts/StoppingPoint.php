<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;

/**
 * A way a body ends: its end, a return (an arrow function's expression), a throw or exit, at the scope tier a call
 * that never returns, and an operation a consumer states as terminating (a throw, an exit, or a never call when it may
 * do either). A throw names how surely a catch of the body takes it (by the thrown class's name at the syntax tier, by
 * the classes a CatchResolver decides for CallEffect::throwing()); an exit is never caught.
 */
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

	private ?string $thrown;

	/**
	 * @param list<int> $positions where the flow it is of stops there
	 */
	public function __construct(
		string $kind,
		Node $node,
		int $caught,
		int $runs,
		array $positions = [],
		?string $thrown = null
	)
	{
		$this->kind = $kind;
		$this->node = $node;
		$this->caught = $caught;
		$this->runs = $runs;
		$this->positions = $positions;
		$this->thrown = $thrown;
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

	/**
	 * The one class an operation a consumer states as terminating throws (Assumptions::withCall() with
	 * CallEffect::terminating() or throwing()); null for several classes, any class, an exit, any other stopping point.
	 */
	public function getThrown(): ?string
	{
		return $this->thrown;
	}

	/** NEVER when no path from the body's entry reaches it. */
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
