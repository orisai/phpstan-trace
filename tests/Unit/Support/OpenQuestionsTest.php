<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use ArrayObject;
use OriPhpstan\Trace\Support\OpenQuestions;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;
use function sort;

final class OpenQuestionsTest extends BaseTestCase
{

	public function testAQuestionAskingItselfIsCutAndItsAnswerKept(): void
	{
		$questions = new OpenQuestions();
		self::assertFalse($questions->ask('a'));
		$questions->enter('a');
		self::assertTrue($questions->ask('a'));
		self::assertSame([true, ['a' => true]], $questions->leave());
		self::assertSame(1, $questions->cuts());
		self::assertSame(1, $questions->generation());
		self::assertFalse($questions->ask('a'));
	}

	public function testLeavingWithoutAFrameSettlesNothing(): void
	{
		self::assertSame([true, []], (new OpenQuestions())->leave());
	}

	/**
	 * @return iterable<string, array{list<string>}>
	 */
	public static function provideOrders(): iterable
	{
		yield 'a first' => [['a', 'b']];
		yield 'b first' => [['b', 'a']];
	}

	/**
	 * @param list<string> $order
	 *
	 * @dataProvider provideOrders
	 */
	public function testTwoQuestionsAskingEachOtherAreCutForEachOtherWhicheverIsAskedFirst(array $order): void
	{
		[$first, $second] = $order;
		$questions = new OpenQuestions();

		// The first round finds the cycle: both answers are provisional, and so is their asker.
		$questions->enter('outer');
		$questions->enter($first);
		self::assertFalse($questions->ask($second));
		$questions->enter($second);
		self::assertTrue($questions->ask($first));
		self::assertSame([false, [$first => true]], $questions->leave());
		self::assertSame([false, [$second => false]], $questions->leave());
		self::assertFalse($questions->leave()[0]);

		// Asked again in any order, each is computed with the other cut, and the answers are kept.
		foreach (['a', 'b'] as $key) {
			$other = $key === 'a' ? 'b' : 'a';
			self::assertFalse($questions->ask($key));
			$questions->enter($key);
			self::assertTrue($questions->ask($other));
			self::assertSame([true, [$other => true]], $questions->leave());
		}

		self::assertFalse($questions->isCut('a'));
		self::assertFalse($questions->isCut('b'));
	}

	/**
	 * A guard re-entering itself directly is cut for itself only, the frames above it provisional while it is open;
	 * re-entered through a question, it runs again nested and joins no cycle.
	 */
	public function testAGuardIsCutForItselfOnlyAndMakesWhatItsCutReachesProvisionalWhileOpen(): void
	{
		$questions = new OpenQuestions();
		$questions->enter('outer');
		self::assertFalse($questions->guard('g'));
		$questions->enterGuard('g');
		$questions->enter('pass', false);
		self::assertTrue($questions->guard('g'));
		self::assertSame([false, []], $questions->leave());
		self::assertSame(['g'], $questions->lastTaint());
		self::assertSame(['g'], $questions->lastCut());
		self::assertTrue($questions->valid(['g']));
		self::assertSame([true, []], $questions->leave());
		self::assertSame([], $questions->lastTaint());
		self::assertFalse($questions->valid(['g']));

		$questions->enterGuard('g');
		self::assertFalse($questions->ask('form'));
		$questions->enter('form');
		self::assertFalse($questions->guard('g'));
		$questions->enterGuard('g');
		self::assertTrue($questions->ask('form'));
		self::assertSame([true, ['form' => true]], $questions->leave());
		self::assertTrue($questions->valid(['g']));
		self::assertSame([true, []], $questions->leave());
		self::assertSame(['form'], $questions->lastCut());
		self::assertSame(['form'], $questions->cycleMembers('form'));
		self::assertSame([true, ['form' => false]], $questions->leave());
		self::assertFalse($questions->valid(['g']));
		self::assertSame([true, []], $questions->leave());
		self::assertSame([], $questions->lastCut());
		self::assertSame(2, $questions->cuts());
	}

	public function testAComputationProvisionalWithNoQuestionOpenRunsAtMostTwice(): void
	{
		$questions = new OpenQuestions();
		$computed = new ArrayObject();
		$always = static function () use ($computed): array {
			$computed->append(true);

			return [$computed->count(), true];
		};

		self::assertSame(2, $questions->settling($always));
		self::assertCount(2, $computed);

		$questions->enter('outer');
		self::assertSame(3, $questions->settling($always));
		self::assertCount(3, $computed);
		$questions->leave();

		$settled = static function () use ($computed): array {
			$computed->append(true);

			return [$computed->count(), false];
		};
		self::assertSame(4, $questions->settling($settled));
		self::assertCount(4, $computed);
	}

	public function testAComputationThatIsNoQuestionIsNeverCutAndRecordsWhatItConsulted(): void
	{
		$questions = new OpenQuestions();
		$questions->enter('form');
		$questions->enter('pass', false);
		self::assertFalse($questions->ask('pass'));
		self::assertTrue($questions->ask('form'));
		self::assertFalse($questions->ask('other'));
		self::assertSame([true, ['pass' => false, 'form' => true, 'other' => false]], $questions->leave());
		self::assertTrue($questions->isCut('form'));
		self::assertSame([true, []], $questions->leave());
		self::assertFalse($questions->isCut('form'));
	}

	public function testTheCutsBeneathAFrameLeaveOutAQuestionCutOnlyInsideItself(): void
	{
		$questions = new OpenQuestions();
		$questions->enter('outer');
		$questions->enter('self');
		self::assertTrue($questions->ask('self'));
		$questions->leave();
		self::assertSame(['self'], $questions->lastCut());
		$questions->reuse(['earlier']);
		$questions->leave();
		self::assertSame(['earlier'], $questions->lastCut());
		self::assertTrue($questions->isIdle());
		self::assertSame(['self'], $questions->cycleMembers('self'));
	}

	public function testTheMembersOfACycle(): void
	{
		$questions = new OpenQuestions();
		$questions->enter('a');
		$questions->enter('b');
		self::assertTrue($questions->ask('a'));
		$questions->leave();
		self::assertSame(['a'], $questions->lastCut());
		$questions->leave();
		self::assertSame(['a'], $questions->lastCut());
		self::assertSame(['a', 'b'], $questions->cycleMembers('b'));
		self::assertSame(['a', 'b'], $questions->cycleMembers('a'));
	}

	public function testAValueIsStorableWithNoCutBeneathItButItsOwnQuestionAndNotProvisional(): void
	{
		$questions = new OpenQuestions();
		$questions->enter('self');
		self::assertTrue($questions->ask('self'));
		$questions->leave();
		self::assertTrue($questions->lastStorable('self'));
		self::assertFalse($questions->lastStorable());

		$questions->enter('a');
		$questions->enter('b');
		self::assertTrue($questions->ask('a'));
		$questions->leave();
		self::assertFalse($questions->lastStorable('b'));
		$questions->leave();
		self::assertFalse($questions->lastStorable('a'));
		self::assertNotSame([], $questions->lastTaint());
	}

	/**
	 * A member of a completed cycle answers with the cuts of its cycle the same whoever asks first: the frame asking it
	 * takes back what leaving it raised and stays storable, but keeps a cut it met itself.
	 */
	public function testTheCutsOfACompletedCycleAreAbsorbedByTheFrameAskingAMember(): void
	{
		$questions = new OpenQuestions();
		$questions->enter('a');
		$questions->enter('b');
		$questions->ask('a');
		$questions->leave();
		$questions->leave();

		$questions->enter('facts', false);
		$questions->enter('b');
		self::assertTrue($questions->ask('a'));
		$questions->leave();
		self::assertSame(['a'], $questions->lastRaised());
		$questions->absorb($questions->lastRaised());
		$questions->leave();
		self::assertSame([], $questions->lastCut());
		self::assertTrue($questions->lastStorable());

		$questions->enter('facts', false);
		$questions->enter('b');
		self::assertTrue($questions->ask('a'));
		$questions->leave();
		$questions->enter('b');
		$questions->ask('a');
		$questions->leave();
		self::assertSame([], $questions->lastRaised());
		$questions->leave();
		self::assertSame(['a'], $questions->lastCut());
	}

	public function testADetachedComputationSeesNoOpenQuestionAndLeavesTheOpenFramesAsTheyWere(): void
	{
		$questions = new OpenQuestions();
		$questions->enter('a');
		$questions->enter('b');
		$questions->ask('a');
		$questions->leave();
		$generation = $questions->generation();

		$cut = $questions->detached(static function () use ($questions): bool {
			self::assertTrue($questions->isIdle());
			$questions->enter('b');
			$cut = $questions->ask('a');
			$questions->leave();

			return $cut;
		});

		self::assertTrue($cut);
		self::assertFalse($questions->isIdle());
		self::assertGreaterThan($generation, $questions->generation());
		self::assertTrue($questions->ask('a'));
		$questions->leave();
		self::assertTrue($questions->isIdle());
	}

	public function testTheContextIsTheSameWhereTheSameQuestionsAreCut(): void
	{
		$questions = new OpenQuestions();
		$idle = $questions->context();
		$questions->enter('a');
		$within = $questions->context();
		self::assertNotSame($idle, $within);

		$questions->enter('pass', false);
		self::assertSame($within, $questions->context(), 'a frame that is no question cuts nothing');
		$questions->enterGuard('guard');
		self::assertNotSame($within, $questions->context());
		$questions->leave();
		$questions->leave();
		self::assertSame($within, $questions->context());

		$questions->enter('b');
		$questions->ask('a');
		$questions->leave();
		self::assertNotSame($within, $questions->context(), 'a cycle got known: b is cut here now');

		$known = $questions->context();
		$questions->enter('b');
		$questions->ask('a');
		$questions->leave();
		self::assertSame($known, $questions->context());
	}

	/**
	 * Every graph of three questions and guards, each asking the others twice: a value taken where the
	 * context is the one it was computed in is what computing it there gives, with the same cuts, and no cycle grows.
	 */
	public function testAValueOfTheSameContextIsTheValueComputedThere(): void
	{
		$taken = 0;
		for ($edges = 0; $edges < 512; $edges++) {
			for ($guards = 0; $guards < 8; $guards++) {
				$questions = new OpenQuestions();
				$kept = [];
				for ($node = 0; $node < 6; $node++) {
					self::answer($questions, $node % 3, $edges, $guards, $kept, $taken);
				}
			}
		}

		self::assertGreaterThan(1_000, $taken);
	}

	/**
	 * @param array<int, array<string, array{int, array{string, list<string>, list<string>}}>>|null $kept null to take no kept value
	 */
	private static function answer(
		OpenQuestions $questions,
		int $node,
		int $edges,
		int $guards,
		?array &$kept,
		int &$taken
	): string
	{
		$guard = ($guards >> $node & 1) === 1;
		if ($guard ? $questions->guard('q' . $node) : $questions->ask('q' . $node)) {
			return '!' . $node;
		}

		if ($guard) {
			$questions->enterGuard('q' . $node);
		} else {
			$questions->enter('q' . $node);
		}

		$context = $questions->context();
		[$generation, $value] = $kept[$node][$context] ?? [null, null];
		if ($value !== null && $generation === $questions->generation()) {
			$taken++;
			$none = null;
			self::assertSame($value, self::pass($questions, $node, $edges, $guards, $none, $taken));
			self::assertSame($context, $questions->context());
		} else {
			$generation = $questions->generation();
			$value = self::pass($questions, $node, $edges, $guards, $kept, $taken);
			if ($kept !== null) {
				$kept[$node][$context] = [$generation, $value];
			}
		}

		$questions->leave();

		return $value[0];
	}

	/**
	 * @param array<int, array<string, array{int, array{string, list<string>, list<string>}}>>|null $kept
	 * @return array{string, list<string>, list<string>} the value, the questions cut and why it is provisional
	 */
	private static function pass(
		OpenQuestions $questions,
		int $node,
		int $edges,
		int $guards,
		?array &$kept,
		int &$taken
	): array
	{
		$questions->enter('pass' . $node, false);
		$value = '';
		for ($read = 0; $read < 6; $read++) {
			if (($edges >> $node * 3 + $read % 3 & 1) === 1) {
				$value .= self::answer($questions, $read % 3, $edges, $guards, $kept, $taken);
			}
		}

		$questions->leave();
		$cut = $questions->lastCut();
		$taint = $questions->lastTaint();
		sort($cut);
		sort($taint);

		return [$node . '(' . $value . ')', $cut, $taint];
	}

	public function testTheComputationsAreCountedByKind(): void
	{
		$questions = new OpenQuestions();
		$questions->computing('pass');
		$questions->computing('facts');
		$questions->computing('pass');
		self::assertSame(['pass' => 2, 'facts' => 1], $questions->computations());
	}

}
