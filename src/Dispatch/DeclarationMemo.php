<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Dispatch;

use PhpParser\Node;
use PHPStan\Reflection\ClassReflection;
use WeakReference;
use function array_fill_keys;
use function array_key_first;
use function array_keys;
use function count;
use function implode;
use function is_int;
use function md5;

/**
 * Answers read from declarations alone, kept for one consumer's traces in a process with the files whose declarations
 * they read. An answer about a node of a body is taken only while both nodes of its key are the ones it was computed for.
 */
final class DeclarationMemo
{

	/** @var array<string, array{array{WeakReference<Node>, WeakReference<Node>}|null, ClassReflection|string|null, int}> */
	private array $entries = [];

	/** @var list<list<string>> the lists of read files, each kept once; an answer has the position of its list */
	private array $lists = [[]];

	/** @var array<string, int> the position of the list a digest of read files makes */
	private array $listOf = [];

	/**
	 * @param array{Node, Node}|null $nodes the node and its body
	 * @return array{ClassReflection|string|null, int}|null the answer and the list of the files it read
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
	 * @param int $list the list of the files it read
	 */
	public function set(string $key, ?array $nodes, $value, int $list): void
	{
		$this->entries[$key] = [
			$nodes === null ? null : [WeakReference::create($nodes[0]), WeakReference::create($nodes[1])],
			$value,
			$list,
		];
	}

	/**
	 * The list of the read files; reads of one list are that list, however often it was read.
	 *
	 * @param array<int|string, true> $read files and the positions of lists, in the order they were first read
	 */
	public function listOf(array $read): int
	{
		if (count($read) < 2) {
			$only = array_key_first($read);
			if ($only === null || is_int($only)) {
				return $only ?? 0;
			}
		}

		$digest = md5(implode("\0", array_keys($read)), true);
		if (isset($this->listOf[$digest])) {
			return $this->listOf[$digest];
		}

		$files = $this->filesOf($read);
		$content = md5(implode("\0", $files), true);
		if (!isset($this->listOf[$content])) {
			$this->listOf[$content] = count($this->lists);
			$this->lists[] = $files;
		}

		return $this->listOf[$digest] = $this->listOf[$content];
	}

	/**
	 * @param array<int|string, true> $read files and the positions of lists, in the order they were first read
	 * @return list<string> each file once, in the order it was first read
	 */
	public function filesOf(array $read): array
	{
		$files = [];
		foreach ($read as $file => $_) {
			if (is_int($file)) {
				$files += array_fill_keys($this->lists[$file], true);
			} else {
				$files[$file] = true;
			}
		}

		return array_keys($files);
	}

	/** The number of different lists of read files. */
	public function countLists(): int
	{
		return count($this->lists);
	}

}
