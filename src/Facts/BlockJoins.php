<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use function array_keys;
use function array_pop;
use function array_reverse;
use function array_values;
use function count;
use function intdiv;
use function ksort;

/**
 * The dominator tree of a body's blocks: where values set in some blocks meet, and which of them a block gets, without a
 * walk over the blocks between (docs/internals/semantics.md#control-flow).
 *
 * @internal
 */
final class BlockJoins
{

	/** The point before the first block. */
	public const START = -1;

	/** @var array<int, int> block => its number in the order of the tree, a block before those it dominates */
	private array $numbers = [];

	/** @var array<int, int> number => how many blocks it dominates, itself included */
	private array $sizes = [];

	/** @var array<int, int> block => its number in an order where it comes after those leading to it but for the loops */
	private array $order = [];

	/** @var array<int, list<int>> block => those leading to it, where there are several */
	private array $sources = [];

	/** @var array<int, array<int, true>> block => where a value set in it meets another one */
	private array $frontier = [];

	/**
	 * @param array<int, list<int>> $edges
	 */
	public function __construct(int $entry, array $edges)
	{
		$nodes = self::order($entry, $edges);
		foreach ($nodes as $order => $node) {
			$this->order[$node] = $order;
		}

		$sources = [];
		foreach ($nodes as $order => $node) {
			foreach ($node === self::START ? [$entry] : $edges[$node] ?? [] as $target) {
				$sources[$this->order[$target]][$order] = true;
			}
		}

		$dominators = self::dominators(count($nodes), $sources);
		foreach ($sources as $target => $from) {
			if (count($from) < 2) {
				continue;
			}

			$list = [];
			foreach ($from as $source => $_) {
				$list[] = $nodes[$source];
				for ($above = $source; $above !== $dominators[$target]; $above = $dominators[$above]) {
					$this->frontier[$nodes[$above]][$nodes[$target]] = true;
				}
			}

			$this->sources[$nodes[$target]] = $list;
		}

		$sizes = [];
		foreach ($nodes as $order => $_) {
			$sizes[$order] = 1;
		}

		for ($order = count($nodes) - 1; $order > 0; $order--) {
			$sizes[$dominators[$order]] += $sizes[$order];
		}

		/** @var array<int, int> $next */
		$next = [];
		foreach ($nodes as $order => $node) {
			$number = 0;
			if ($order > 0) {
				$number = $next[$dominators[$order]];
				$next[$dominators[$order]] = $number + $sizes[$order];
			}

			$next[$order] = $number + 1;
			$this->numbers[$node] = $number;
			$this->sizes[$number] = $sizes[$order];
		}
	}

	public function isReached(int $block): bool
	{
		return isset($this->numbers[$block]);
	}

	/**
	 * The blocks where values set in the given ones meet, those meeting there set by such a meeting included.
	 *
	 * @param list<int> $blocks
	 * @return array<int, list<int>> the block => those leading to it
	 */
	public function of(array $blocks): array
	{
		$joins = [];
		while ($blocks !== []) {
			foreach ($this->frontier[array_pop($blocks)] ?? [] as $join => $_) {
				if (!isset($joins[$join])) {
					$joins[$join] = $this->sources[$join];
					$blocks[] = $join;
				}
			}
		}

		return $joins;
	}

	/** The position of a block among others as they run, the loops aside. */
	public function orderOf(int $block): int
	{
		return $this->order[$block];
	}

	/**
	 * @param array<int, mixed> $blocks
	 * @return array{list<int>, list<int>, list<int>} the blocks for above(): their numbers in order, themselves and the
	 *     index of the nearest one dominating each (-1 for none)
	 */
	public function tree(array $blocks): array
	{
		$byNumber = [];
		foreach (array_keys($blocks) as $block) {
			$byNumber[$this->numbers[$block]] = $block;
		}

		ksort($byNumber);
		$numbers = array_keys($byNumber);
		/** @var list<int> $parents */
		$parents = [];
		foreach ($numbers as $index => $number) {
			$parent = $index - 1;
			while ($parent >= 0 && $numbers[$parent] + $this->sizes[$numbers[$parent]] <= $number) {
				$parent = $parents[$parent];
			}

			$parents[] = $parent;
		}

		return [$numbers, array_values($byNumber), $parents];
	}

	/**
	 * The nearest block of the tree on every path to the block, itself where it is one of them.
	 *
	 * @param array{list<int>, list<int>, list<int>} $tree with START
	 */
	public function above(array $tree, int $block): int
	{
		[$numbers, $blocks, $parents] = $tree;
		$number = $this->numbers[$block];
		$low = 0;
		$high = count($numbers) - 1;
		while ($low < $high) {
			$middle = intdiv($low + $high + 1, 2);
			if ($numbers[$middle] <= $number) {
				$low = $middle;
			} else {
				$high = $middle - 1;
			}
		}

		while ($numbers[$low] + $this->sizes[$numbers[$low]] <= $number) {
			$low = $parents[$low];
		}

		return $blocks[$low];
	}

	/**
	 * @param array<int, list<int>> $edges
	 * @return list<int> the blocks the entry reaches, each after those leading to it but for the loops
	 */
	private static function order(int $entry, array $edges): array
	{
		$seen = [];
		$left = [];
		$work = [$entry];
		while ($work !== []) {
			$block = $work[count($work) - 1];
			if (isset($seen[$block])) {
				array_pop($work);
				$left[$block] ??= true;

				continue;
			}

			$seen[$block] = true;
			foreach ($edges[$block] ?? [] as $target) {
				if (!isset($seen[$target])) {
					$work[] = $target;
				}
			}
		}

		return [self::START, ...array_reverse(array_keys($left))];
	}

	/**
	 * @param array<int, array<int, true>> $sources
	 * @return array<int, int> the nearest block on every path to each one, by the numbers of the order
	 */
	private static function dominators(int $count, array $sources): array
	{
		$dominators = [0 => 0];
		do {
			$changed = false;
			for ($node = 1; $node < $count; $node++) {
				$nearest = -1;
				foreach ($sources[$node] as $source => $_) {
					if (!isset($dominators[$source])) {
						continue;
					}

					$nearest = $nearest === -1 ? $source : $nearest;
					while ($nearest !== $source) {
						while ($nearest > $source) {
							$nearest = $dominators[$nearest];
						}

						while ($source > $nearest) {
							$source = $dominators[$source];
						}
					}
				}

				if (($dominators[$node] ?? -1) !== $nearest) {
					$dominators[$node] = $nearest;
					$changed = true;
				}
			}
		} while ($changed);

		return $dominators;
	}

}
