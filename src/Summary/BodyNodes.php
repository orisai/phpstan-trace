<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Summary;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Function_;
use function is_array;

/** The nodes of a body that belong to it: a function or class declared inside it is a body of its own. */
final class BodyNodes
{

	private function __construct()
	{
	}

	/**
	 * With $ownBody, a closure or an arrow function inside the nodes is a body of its own too.
	 *
	 * @param array<Node> $nodes
	 * @param callable(Node): bool $filter
	 * @return list<Node>
	 */
	public static function find(array $nodes, callable $filter, bool $ownBody = false): array
	{
		$found = [];
		foreach ($nodes as $node) {
			self::collect($node, $filter, $found, $ownBody);
		}

		return $found;
	}

	/**
	 * @param callable(Node): bool $filter
	 * @param list<Node> $found
	 */
	private static function collect(Node $node, callable $filter, array &$found, bool $ownBody): void
	{
		if (
			$node instanceof Function_
			|| $node instanceof ClassLike
			|| ($ownBody && ($node instanceof Closure || $node instanceof ArrowFunction))
		) {
			return;
		}

		if ($filter($node)) {
			$found[] = $node;
		}

		foreach ($node->getSubNodeNames() as $name) {
			// @phpstan-ignore property.dynamicName
			$sub = $node->$name;
			if ($sub instanceof Node) {
				self::collect($sub, $filter, $found, $ownBody);
			} elseif (is_array($sub)) {
				foreach ($sub as $item) {
					if ($item instanceof Node) {
						self::collect($item, $filter, $found, $ownBody);
					}
				}
			}
		}
	}

}
