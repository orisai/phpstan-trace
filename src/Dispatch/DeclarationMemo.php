<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Dispatch;

use PhpParser\Node;
use PHPStan\Reflection\ClassReflection;
use WeakReference;

/**
 * Answers read from declarations alone, kept for the traces of one consumer in a process, each with the files whose
 * declarations it read: a trace taking an answer depends on them as the trace computing it did. An answer about a node
 * of a body, whose key names both by their identities, is taken only while both are the nodes it was computed for.
 */
final class DeclarationMemo
{

	/** @var array<string, array{array{WeakReference<Node>, WeakReference<Node>}|null, ClassReflection|string|null, list<string>}> */
	private array $entries = [];

	/**
	 * @param array{Node, Node}|null $nodes the node and its body
	 * @return array{ClassReflection|string|null, list<string>}|null
	 */
	public function get(string $key, ?array $nodes): ?array
	{
		$entry = $this->entries[$key] ?? null;
		if ($entry === null) {
			return null;
		}

		$known = $entry[0];
		if ($known === null || $nodes === null) {
			return $known === $nodes ? [$entry[1], $entry[2]] : null;
		}

		return $known[0]->get() === $nodes[0] && $known[1]->get() === $nodes[1] ? [$entry[1], $entry[2]] : null;
	}

	/**
	 * @param array{Node, Node}|null $nodes the node and its body
	 * @param ClassReflection|string|null $value
	 * @param list<string> $files
	 */
	public function set(string $key, ?array $nodes, $value, array $files): void
	{
		$this->entries[$key] = [
			$nodes === null ? null : [WeakReference::create($nodes[0]), WeakReference::create($nodes[1])],
			$value,
			$files,
		];
	}

}
