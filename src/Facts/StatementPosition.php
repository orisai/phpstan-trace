<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;
use PhpParser\Node\Stmt;

/**
 * A statement of a body in the list holding it: the list's owner (the body, a statement, or a part of one: an elseif,
 * else, case, catch or finally), the owner's sub-node holding the list, and the statement's index there.
 */
final class StatementPosition
{

	private Stmt $statement;

	private Node $owner;

	private string $list;

	private int $index;

	public function __construct(Stmt $statement, Node $owner, string $list, int $index)
	{
		$this->statement = $statement;
		$this->owner = $owner;
		$this->list = $list;
		$this->index = $index;
	}

	public function getStatement(): Stmt
	{
		return $this->statement;
	}

	public function getOwner(): Node
	{
		return $this->owner;
	}

	public function getList(): string
	{
		return $this->list;
	}

	public function getIndex(): int
	{
		return $this->index;
	}

	/** Whether the other position is of the same list. */
	public function isInListOf(self $other): bool
	{
		return $this->owner === $other->owner && $this->list === $other->list;
	}

}
