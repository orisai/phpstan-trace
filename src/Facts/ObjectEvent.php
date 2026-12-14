<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;

/** What happens to an object at a node of the body (its kind), and how surely the object's state changes there. */
final class ObjectEvent
{

	/** A property or offset written through a variable holding the object. */
	public const WRITE = 'write';

	public const CALL = 'call';

	public const ARGUMENT = 'argument';

	/** Code the body cannot see reaches the object: a call while it has escaped. */
	public const UNKNOWN_CODE = 'unknownCode';

	public const RUN = 'run';

	/** Stored outside, returned, thrown or captured by an escaping closure. */
	public const ESCAPE = 'escape';

	public const RETURN = 'return';

	public const CLONED = 'cloned';

	public const DISCARDED_COPY = 'discardedCopy';

	private string $kind;

	private LocalObject $object;

	private Node $node;

	private int $modification;

	private Reason $reason;

	/** @var array<int, int> */
	private array $positions;

	/**
	 * @param array<int, int> $positions position => modification there
	 */
	public function __construct(
		string $kind,
		LocalObject $object,
		Node $node,
		int $modification,
		Reason $reason,
		array $positions = []
	)
	{
		$this->kind = $kind;
		$this->object = $object;
		$this->node = $node;
		$this->modification = $modification;
		$this->reason = $reason;
		$this->positions = $positions;
	}

	public function getKind(): string
	{
		return $this->kind;
	}

	public function getObject(): LocalObject
	{
		return $this->object;
	}

	public function getNode(): Node
	{
		return $this->node;
	}

	/**
	 * @return int how surely the object's state changes there, NEVER for an event that changes nothing
	 */
	public function getModification(): int
	{
		return $this->modification;
	}

	public function isModification(): bool
	{
		return $this->modification !== Tier::NEVER;
	}

	public function getReason(): Reason
	{
		return $this->reason;
	}

	/**
	 * @return array<int, int>
	 *
	 * @internal
	 */
	public function getPositions(): array
	{
		return $this->positions;
	}

}
