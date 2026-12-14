<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;

/**
 * A place of a body where effects happen, numbered in evaluation order from 0, the body's entry; never compared across
 * bodies.
 */
final class Point
{

	private int $id;

	private Node $node;

	public function __construct(int $id, Node $node)
	{
		$this->id = $id;
		$this->node = $node;
	}

	public function getId(): int
	{
		return $this->id;
	}

	public function isEntry(): bool
	{
		return $this->id === 0;
	}

	public function getNode(): Node
	{
		return $this->node;
	}

	public function getLine(): int
	{
		return $this->node->getStartLine();
	}

	public function getPosition(): int
	{
		return $this->node->getStartFilePos();
	}

}
