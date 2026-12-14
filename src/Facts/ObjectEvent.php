<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;

/**
 * What happens to an object at a node of the body: a property or offset written through a variable holding it, a
 * method called on it, handed to a call, reached by code the body cannot see (a call while it has escaped), run (a
 * closure), escaping (stored outside, returned, thrown, captured by an escaping closure), cloned, a copy discarded. The
 * modification is how surely the object's state changes there (NEVER for an event that changes nothing).
 */
final class ObjectEvent
{

	public const WRITE = 'write';

	public const CALL = 'call';

	public const ARGUMENT = 'argument';

	public const UNKNOWN_CODE = 'unknownCode';

	public const RUN = 'run';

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
