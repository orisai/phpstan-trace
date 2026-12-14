<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit;

use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\PositionedAssignments;

/**
 * A domain implementing PositionEffects is told each call and assignment of a split statement where it runs and left the
 * leaf's own assignment at the statement's end, each once; one without it reads them all at the end (AssignmentMarks).
 */
final class PositionEffectsTest extends PHPStanTestCase
{

	use TracesFixtures;

	public function testAStatementTheLeafCompletesGoesToLeaf(): void
	{
		self::assertSame(
			[['next' => '=$a, first, leaf:$a after first'], ['leaf' => 1]],
			$this->positioned('aStatementsOwnAssignment'),
		);
		self::assertSame(
			[['next' => '=$a, =$b, leaf:$a after =$b, leaf:$b after -'], ['leaf' => 1]],
			$this->positioned('nestedAssignmentsCompletedByTheLeaf'),
		);
	}

	public function testAnAssignmentIsTakenWhereItRuns(): void
	{
		self::assertSame(
			['next' => '=$a, leaf:$a after -, opaque:unbound:?:T, seen:T'],
			$this->leafOnly('aLocalBeforeALaterCall'),
		);
		self::assertSame(
			[['next' => '=$a, at:$a after -, opaque:unbound:?:T, seen:T'], ['called' => 3, 'assigned' => 1, 'splitLeaf' => 1]],
			$this->positioned('aLocalBeforeALaterCall'),
		);
		self::assertSame(
			['next' => '=$this->held, first, leaf:$this->held after first, opaque:unbound:?:T'],
			$this->leafOnly('aPropertyBeforeALaterCall'),
			'read after the call it precedes',
		);
		self::assertSame(
			[
				['next' => '=$this->held, at:$this->held after -, first, opaque:unbound:?:T'],
				['called' => 3, 'assigned' => 1, 'splitLeaf' => 1],
			],
			$this->positioned('aPropertyBeforeALaterCall'),
		);
		self::assertSame(
			[['next' => '=$a, at:$a after first, first, opaque:unbound:?:T'], ['called' => 3, 'assigned' => 1, 'splitLeaf' => 1]],
			$this->positioned('anAssignmentAfterACall'),
		);
	}

	public function testASplitLeafIsLeftItsOwnAssignmentOnly(): void
	{
		self::assertSame(
			[
				['next' => '=$a, =$b, at:$a after -, first, opaque:unbound:?:T, split:$b after =$a first'],
				['called' => 3, 'assigned' => 1, 'splitLeaf' => 1],
			],
			$this->positioned('theRootOfASplitStatement'),
		);
		self::assertSame(
			[
				['next' => '=$a, =$b, at:$a after =$b, at:$b after -, first, opaque:unbound:?:T'],
				['called' => 3, 'assigned' => 2, 'splitLeaf' => 1],
			],
			$this->positioned('nestedAssignments'),
			'the inner one first',
		);
	}

	public function testAnAssignmentInAnArmIsTakenOnThePathsRunningIt(): void
	{
		self::assertSame(
			['next' => '=$a, first, leaf:$a after first, opaque:unbound:?:'],
			$this->leafOnly('anAssignmentInAnArm'),
			'on every path',
		);
		self::assertSame(
			[
				['next' => '=$a (maybe), at:$a after - (maybe), first, opaque:unbound:?:'],
				['called' => 3, 'assigned' => 1, 'splitLeaf' => 1],
			],
			$this->positioned('anAssignmentInAnArm'),
		);
	}

	public function testAnAssignmentOfALoopsHeaderIsTakenOnEachRun(): void
	{
		self::assertSame(
			[
				['next' => '=$a, at:$a after =$a body first (maybe), at:$a after first, body (maybe), first'],
				['called' => 4, 'assigned' => 2, 'splitLeaf' => 2],
			],
			$this->positioned('anAssignmentInALoopCondition'),
		);
		self::assertSame(
			['next' => '=$i, body (maybe), first (maybe), leaf:$i after -'],
			$this->leafOnly('anAssignmentInALoopStep'),
			'a step has no leaf',
		);
		self::assertSame(
			[
				['next' => '=$i, at:$i after =$i body first (maybe), body (maybe), first (maybe), leaf:$i after -'],
				['leaf' => 1, 'assigned' => 2],
			],
			$this->positioned('anAssignmentInALoopStep'),
		);
	}

	public function testACallOfASplitStatementIsToldWhereItIsMade(): void
	{
		self::assertSame(
			[
				['next' => '=$a, at:$a after rendered, opaque:unbound:?:T, render:after -, rendered'],
				['called' => 3, 'assigned' => 1, 'splitLeaf' => 1],
			],
			$this->positioned('aCallBeforeAnAssignment'),
		);
		self::assertSame(
			[
				['next' => '=$a, at:$a after -, opaque:unbound:?:T, render:after =$a, rendered'],
				['called' => 3, 'assigned' => 1, 'splitLeaf' => 1],
			],
			$this->positioned('aCallAfterAnAssignment'),
		);
		self::assertSame(
			[['next' => '=$a, leaf:$a after -, opaque:unbound:?:'], ['leaf' => 1]],
			$this->positioned('aCallOfAStatementNotSplit'),
			'read at its leaf',
		);
	}

	/**
	 * The catch is entered before and after each position that may throw, each path apart: after throwing() with $a
	 * taken and $b not.
	 */
	public function testACatchSeesTheAssignmentsBeforeTheThrowingPosition(): void
	{
		self::assertSame(
			[
				'next' => '=$a (maybe), =$b (maybe), =$c (maybe), first (maybe), leaf:$a after first second (maybe), '
					. 'leaf:$b after =$a first second (maybe), leaf:$c after - (maybe), leaf:$c after =$a =$b first '
					. 'second (maybe), leaf:$c after first (maybe), leaf:$c after first second (maybe), '
					. 'opaque:unbound:?: (maybe), second (maybe)',
			],
			$this->leafOnly('aThrowingPositionBetweenTwoAssignments', new PartitionedMarkState([])),
		);
		self::assertSame(
			[
				[
					'next' => '=$a (maybe), =$b (maybe), =$c (maybe), at:$a after first (maybe), at:$b after =$a first '
						. 'second (maybe), first (maybe), leaf:$c after - (maybe), leaf:$c after =$a =$b first second '
						. '(maybe), leaf:$c after =$a first (maybe), leaf:$c after =$a first second (maybe), leaf:$c '
						. 'after first (maybe), opaque:unbound:?: (maybe), second (maybe)',
				],
				['called' => 4, 'assigned' => 2, 'splitLeaf' => 1, 'leaf' => 8],
			],
			$this->positioned('aThrowingPositionBetweenTwoAssignments', new PartitionedMarkState([])),
		);
	}

	/**
	 * @return array<string, string>
	 */
	private function leafOnly(string $method, ?MarkState $marks = null): array
	{
		return $this->traceCounting(PositionedAssignments::class, $method, $marks, new LeafAssignmentHooks())[0];
	}

	/**
	 * @return array{array<string, string>, array<string, int>}
	 */
	private function positioned(string $method, ?MarkState $marks = null): array
	{
		$hooks = new PositionAssignmentHooks();

		return [$this->traceCounting(PositionedAssignments::class, $method, $marks, $hooks)[0], $hooks->getCounts()];
	}

}
