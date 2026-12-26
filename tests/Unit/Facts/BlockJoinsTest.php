<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\BlockJoins;
use PHPUnit\Framework\TestCase;
use function array_keys;
use function sort;

final class BlockJoinsTest extends TestCase
{

	public function testValuesOfTheBranchesMeetAfterThem(): void
	{
		$joins = new BlockJoins(0, [0 => [1, 2], 1 => [3], 2 => [3], 3 => [4], 4 => []]);

		self::assertSame([3 => [1, 2]], self::sorted($joins->of([1])));
		self::assertSame([], $joins->of([0]), 'no path misses the value');
		$tree = $joins->tree([BlockJoins::START => true, 1 => true, 3 => true]);
		self::assertSame(BlockJoins::START, $joins->above($tree, 2));
		self::assertSame(1, $joins->above($tree, 1));
		self::assertSame(3, $joins->above($tree, 4));
	}

	public function testAValueOfALoopMeetsTheOneBeforeItAtTheHead(): void
	{
		$joins = new BlockJoins(0, [0 => [1], 1 => [2, 3], 2 => [1], 3 => []]);

		self::assertSame([1 => [0, 2]], self::sorted($joins->of([2])));
	}

	public function testAMeetingIsAValueMeetingOthers(): void
	{
		$joins = new BlockJoins(0, [0 => [1, 5], 1 => [2, 3], 2 => [4], 3 => [4], 4 => [5], 5 => []]);

		self::assertSame([4 => [2, 3], 5 => [0, 4]], self::sorted($joins->of([2])));
	}

	public function testTheFirstBlockIsAMeetingWhereALoopLeadsBackToIt(): void
	{
		$joins = new BlockJoins(0, [0 => [1, 2], 1 => [0], 2 => []]);

		self::assertSame([0 => [BlockJoins::START, 1]], self::sorted($joins->of([1])));
	}

	public function testABlockTheEntryDoesNotReachIsLeftOut(): void
	{
		$joins = new BlockJoins(0, [0 => [2], 1 => [2], 2 => []]);

		self::assertFalse($joins->isReached(1));
		self::assertSame([], $joins->of([0]));
	}

	/**
	 * @param array<int, list<int>> $joins
	 * @return array<int, list<int>>
	 */
	private static function sorted(array $joins): array
	{
		$sorted = [];
		$blocks = array_keys($joins);
		sort($blocks);
		foreach ($blocks as $block) {
			$sources = $joins[$block];
			sort($sources);
			$sorted[$block] = $sources;
		}

		return $sorted;
	}

}
