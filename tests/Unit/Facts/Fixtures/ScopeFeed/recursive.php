<?php declare(strict_types = 1);

namespace ScopeFeedRecursive;

use ArrayObject;

/**
 * @phpstan-type Tree array{value: int, children: list<Tree>}
 */
final class Node
{

	/** @var list<Tree> */
	public array $trees = [];

	/**
	 * @param Tree $tree
	 * @param-out Tree $out
	 */
	public function walk(array $tree, ?array &$out): void
	{
		$out = $tree;
	}

}

/**
 * @phpstan-type Json null|bool|int|float|string|array<Json>
 * @param Json $json
 * @param __recursive<array<string, string|__recursion>> $nested
 * @param __recursive<ArrayObject<int, __recursion>> $objects
 * @param __recursive<list<list<__recursion>>> $deep
 * @param callable(__recursive<array<string, __recursion>>): void $f
 */
function recursive($json, array $nested, ArrayObject $objects, array $deep, callable $f, Node $node): void
{
	$x = 1;
	if ($json) {
		$x = 2;
	}

	foreach ($nested as $value) {
		$x = 3;
	}

	do {
		$inner = $deep[0] ?? [];
	} while ($inner !== []);

	$copy = clone $objects;
	$f($nested);
	$node->walk($node->trees[0], $out);
	$y = $json ?? 'none';
	$z = filter_var($nested, FILTER_DEFAULT, FILTER_REQUIRE_ARRAY);
	echo $x;
	echo $out;
	dumpObjects($copy);
}
