<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Compose;

use OriPhpstan\Trace\Compose\Flow;
use OriPhpstan\Trace\Compose\PathState;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;
use function array_map;
use function range;

final class FlowPartitionTest extends BaseTestCase
{

	public function testPathsOfDifferentPartitionsStayApartUpToTheBound(): void
	{
		$flow = new Flow();
		foreach (range(1, Flow::MAX_PARTITIONS) as $part) {
			$flow->add(Flow::NEXT, new PathState(['v' => 'x'], new PartitionState((string) $part)), '');
		}

		$flow->add(Flow::NEXT, new PathState(['v' => 'x'], new PartitionState('1')), '');
		$flow->add(Flow::NEXT, new PathState(['v' => 'y'], new PartitionState('1')), '');

		self::assertCount(Flow::MAX_PARTITIONS + 1, $flow->states(Flow::NEXT));
	}

	public function testPastTheBoundThePathsJoinApart(): void
	{
		$flow = new Flow();
		foreach (range(1, Flow::MAX_PARTITIONS + 1) as $part) {
			$flow->add(Flow::NEXT, new PathState(['v' => 'x'], new PartitionState((string) $part)), '');
		}

		$states = $flow->states(Flow::NEXT);
		self::assertSame([true], array_map(static function (PathState $state): bool {
			$domain = $state->getDomain();
			self::assertInstanceOf(PartitionState::class, $domain);

			return $domain->apart;
		}, $states));
	}

	public function testAPathJoinedWithItselfHoldsTheSame(): void
	{
		$state = new PathState(['v' => 'x'], new PartitionState('1'), ['body' => ['a' => ['one' => true]]]);
		$joined = $state->joinedWith($state, 'on no other path');

		self::assertSame($state->getDomain(), $joined->getDomain());
		self::assertTrue($joined->holdsTheSameAs($state));
		self::assertFalse($joined->holdsTheSameAs($state->withLocal('body', 'a', ['two' => true])));
		self::assertFalse($joined->holdsTheSameAs($state->withDomain(new PartitionState('1'))));
	}

}
