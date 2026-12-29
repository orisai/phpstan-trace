<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use ArrayObject;
use OriPhpstan\Trace\Support\OpenQuestions;
use OriPhpstan\Trace\Support\QuestionConditions;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;
use function array_diff;
use function array_pop;
use function array_values;
use function count;
use function implode;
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

	/** The pass around a question keeps nothing of its first computation where no other question of its cycle is open. */
	public function testAQuestionWhoseCycleIsClosedBeneathItIsSettledThere(): void
	{
		$questions = new OpenQuestions();
		$computed = 0;
		$form = static function () use ($questions, &$computed): array {
			$computed++;
			$questions->ask('form');
			$questions->enter('form');
			$cut = $questions->ask('handler');
			if (!$cut) {
				$questions->enter('handler');
				$questions->ask('form');
				$questions->leave();
			}

			[$settled] = $questions->leave();

			return [$cut, !$settled];
		};

		$questions->enter('pass', false);
		$questions->ask('other');
		$generation = $questions->generation();
		self::assertTrue($questions->settling($form, 'form'));
		self::assertSame(2, $computed);
		self::assertNotSame($generation, $questions->generation());
		self::assertSame([true, ['other' => false, 'form' => false]], $questions->leave());
		self::assertSame(['handler'], $questions->lastCut());

		// Beneath another question of the cycle it is cut, so its answer is provisional till that one is settled.
		$questions->enter('page');
		$inner = static function () use ($questions, &$computed): array {
			$computed++;
			$questions->ask('control');
			$questions->enter('control');
			$questions->ask('page');
			[$settled] = $questions->leave();

			return [null, !$settled];
		};
		$questions->settling($inner, 'control');
		self::assertSame(3, $computed);
		self::assertFalse($questions->leave()[0]);
	}

	public function testAQuestionProvisionalForAnOpenGuardIsNotSettledBeneathIt(): void
	{
		$questions = new OpenQuestions();
		$computed = 0;
		$questions->enterGuard('row');
		$questions->settling(static function () use ($questions, &$computed): array {
			$computed++;
			$questions->enter('pass', false);
			$questions->guard('row');
			[$settled] = $questions->leave();

			return [null, !$settled];
		}, 'form');
		self::assertSame(1, $computed);
	}

	/**
	 * Every graph of three questions, each read beneath a pass: a question settled where it is asked is answered as one
	 * settled with no question open, with fewer computations.
	 */
	public function testAnAnswerIsTheSameWhereverItIsSettled(): void
	{
		$computed = [new ArrayObject(), new ArrayObject()];
		for ($edges = 0; $edges < 512; $edges++) {
			foreach ([[0, 1, 2], [2, 1, 0], [1, 0, 2]] as $order) {
				$answers = [];
				foreach ([false, true] as $where => $inPlace) {
					$questions = new OpenQuestions();
					$kept = new ArrayObject();
					$provisional = new ArrayObject();
					foreach ($order as $node) {
						$answers[$where][] = self::settled(
							$questions,
							$node,
							$edges,
							$inPlace,
							$kept,
							$provisional,
							$computed[$where],
						);
					}
				}

				self::assertSame($answers[0], $answers[1], 'edges ' . $edges . ', order ' . implode($order));
			}
		}

		self::assertLessThan(count($computed[0]), count($computed[1]));
	}

	/**
	 * @param ArrayObject<int, array{string, list<string>}> $kept
	 * @param ArrayObject<int, array{int, string, list<string>}> $provisional
	 * @param ArrayObject<int, int> $computed
	 */
	private static function settled(
		OpenQuestions $questions,
		int $node,
		int $edges,
		bool $inPlace,
		ArrayObject $kept,
		ArrayObject $provisional,
		ArrayObject $computed
	): string
	{
		$question = 'q' . $node;
		$attempt = static function () use (
			$questions,
			$node,
			$question,
			$edges,
			$inPlace,
			$kept,
			$provisional,
			$computed
		): array {
			if ($questions->ask($question)) {
				return ['!' . $node, false];
			}

			if (isset($kept[$node])) {
				$questions->reuse($kept[$node][1]);

				return [$kept[$node][0], false];
			}

			$generation = $questions->generation();
			if (isset($provisional[$node]) && $provisional[$node][0] === $generation) {
				$questions->reuse($provisional[$node][2]);
				$questions->taint();

				return [$provisional[$node][1], false];
			}

			$computed->append($node);
			$questions->enter($question);
			$questions->enter('pass' . $node, false);
			$value = '';
			for ($read = 0; $read < 3; $read++) {
				if (($edges >> $node * 3 + $read & 1) === 1) {
					$value .= self::settled($questions, $read, $edges, $inPlace, $kept, $provisional, $computed);
				}
			}

			$questions->leave();
			[$settled] = $questions->leave();
			$value = $node . '(' . $value . ')';
			$cut = array_values(array_diff($questions->lastCut(), [$question]));
			if ($settled) {
				$kept[$node] = [$value, $cut];
			} else {
				$provisional[$node] = [$generation, $value, $cut];
			}

			$questions->reuse($cut);

			return [$value, !$settled];
		};

		return $questions->settling($attempt, $inPlace ? $question : null);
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

	public function testAValueHoldsWhereWhatItAskedForIsCutAsItWas(): void
	{
		$questions = new OpenQuestions();
		$questions->enter('outer');
		$conditions = self::conditionsOf($questions, static function () use ($questions): void {
			$questions->ask('a');
		});
		self::assertTrue($questions->holds($conditions));

		$questions->enter('b');
		self::assertTrue($questions->holds($conditions), 'nothing asked for b');
		$questions->enter('a');
		self::assertFalse($questions->holds($conditions));
		$questions->leave();
		$questions->leave();
		$questions->leave();
		self::assertTrue($questions->holds($conditions), 'nor for outer');
	}

	public function testAValueDuringWhichACycleGrewHoldsNowhere(): void
	{
		$questions = new OpenQuestions();
		$questions->enter('a');
		$questions->enter('pass', false);
		$questions->enter('b');
		$questions->ask('a');
		$questions->leave();
		$questions->leave();
		self::assertNull($questions->lastConditions());
	}

	public function testAValueDoesNotHoldOnceQuestionsItAskedForAreOneCycle(): void
	{
		$questions = new OpenQuestions();
		$conditions = self::conditionsOf($questions, static function () use ($questions): void {
			$questions->ask('a');
			$questions->ask('b');
		});
		self::assertTrue($questions->holds($conditions));

		$questions->enter('a');
		$questions->enter('b');
		$questions->ask('a');
		$questions->leave();
		$questions->leave();
		self::assertFalse($questions->holds($conditions), 'b is cut beneath a now');
	}

	/**
	 * A provisional answer given again asks for nothing, what it was computed with is what the value depends on.
	 */
	public function testAValueDependsOnWhatAProvisionalAnswerItWasGivenAskedFor(): void
	{
		$questions = new OpenQuestions();
		$questions->enter('outer');
		$questions->enter('answer');
		$questions->ask('beneath');
		$questions->taint();
		$questions->leave();
		$conditions = self::conditionsOf($questions, static function () use ($questions): void {
			$questions->ask('answer');
			$questions->taint();
		});
		self::assertTrue($questions->holds($conditions));

		$questions->enter('beneath');
		self::assertFalse($questions->holds($conditions));
		$questions->leave();
		$questions->leave();
		self::assertFalse($questions->holds($conditions), 'provisional for a cycle: only in its generation');
	}

	/**
	 * A guard read beneath a question is not cut by one open around the value, whichever is open there.
	 */
	public function testAValueDependsOnTheGuardsItReadWithNoQuestionInBetween(): void
	{
		$questions = new OpenQuestions();
		$questions->enter('outer');
		$direct = self::conditionsOf($questions, static function () use ($questions): void {
			$questions->guard('g');
		});
		$beneath = self::conditionsOf($questions, static function () use ($questions): void {
			$questions->enter('a');
			$questions->guard('g');
			$questions->leave();
		});

		$questions->enterGuard('g');
		self::assertFalse($questions->holds($direct));
		self::assertTrue($questions->holds($beneath));
	}

	public function testAQuestionOnlyLookedAtClosesNoCycleWhereTheValueIsTaken(): void
	{
		$questions = new OpenQuestions();
		$questions->enter('a');
		$looked = self::conditionsOf($questions, static function () use ($questions): void {
			$questions->isCut('a');
		});
		$questions->enter('b');
		$questions->assume($looked);
		self::assertSame(['b'], $questions->cycleMembers('b'));

		$questions->leave();
		$asked = self::conditionsOf($questions, static function () use ($questions): void {
			$questions->ask('a');
		});
		$questions->enter('b');
		$questions->assume($asked);
		self::assertSame(['a', 'b'], $questions->cycleMembers('b'));
	}

	public function testAskingWhetherAKeptValueMayBeGivenIsNoReadOfTheOpenFrame(): void
	{
		$questions = new OpenQuestions();
		$questions->enter('outer');
		$conditions = self::conditionsOf($questions, static function () use ($questions): void {
			self::assertTrue($questions->areCutAs(['outer' => true, 'a' => false]));
			self::assertFalse($questions->areCutAs(['a' => true]));
		});
		self::assertSame([], $conditions->getCut());
		self::assertSame([], $conditions->getGuards());
	}

	/**
	 * @param callable(): void $compute
	 */
	private static function conditionsOf(OpenQuestions $questions, callable $compute): QuestionConditions
	{
		$questions->enter('pass', false);
		$compute();
		$questions->leave();
		$conditions = $questions->lastConditions();
		self::assertNotNull($conditions);

		return $conditions;
	}

	/**
	 * Every graph of three questions and guards, each asking twice and looking whether the next is cut, answers the same
	 * with every value whose conditions hold taken as with every value computed.
	 */
	public function testAValueWhoseConditionsHoldIsTheValueComputedThere(): void
	{
		$taken = $acrossGenerations = $never = 0;
		for ($edges = 0; $edges < 512; $edges++) {
			for ($guards = 0; $guards < 8; $guards++) {
				$computed = $reused = [];
				$none = null;
				$kept = [];
				$computing = new OpenQuestions();
				$reusing = new OpenQuestions();
				for ($node = 0; $node < 6; $node++) {
					self::conditional($computing, $node % 3, $edges, $guards, $none, $computed, $never, $never);
					self::conditional($reusing, $node % 3, $edges, $guards, $kept, $reused, $taken, $acrossGenerations);
					self::assertSame(
						array_pop($computed),
						array_pop($reused),
						'edges ' . $edges . ', guards ' . $guards . ', asked ' . $node,
					);
				}
			}
		}

		self::assertGreaterThan(1_000, $taken);
		self::assertGreaterThan(1_000, $acrossGenerations);
	}

	/**
	 * @param array<int, list<array{QuestionConditions, int, string, list<string>, list<string>}>>|null $kept null to compute
	 *     every value
	 * @param list<array{string, list<string>, list<string>, bool}> $log
	 */
	private static function conditional(
		OpenQuestions $questions,
		int $node,
		int $edges,
		int $guards,
		?array &$kept,
		array &$log,
		int &$taken,
		int &$acrossGenerations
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

		$value = null;
		foreach ($kept[$node] ?? [] as [$conditions, $generation, $was, $cut, $taint]) {
			if ($questions->holds($conditions)) {
				$questions->assume($conditions);
				$questions->reuse($cut);
				$questions->taint($taint);
				$taken++;
				$acrossGenerations += $generation !== $questions->generation() ? 1 : 0;
				$value = $was;

				break;
			}
		}

		if ($value === null) {
			$generation = $questions->generation();
			$questions->enter('pass' . $node, false);
			$value = '';
			for ($read = 0; $read < 6; $read++) {
				if (($edges >> $node * 3 + $read % 3 & 1) === 1) {
					$value .= self::conditional(
						$questions,
						$read % 3,
						$edges,
						$guards,
						$kept,
						$log,
						$taken,
						$acrossGenerations,
					);
				}
			}

			$value = $node . '(' . $value . ($questions->isCut('q' . ($node + 1) % 3) ? '?' : '') . ')';
			$questions->leave();
			$conditions = $questions->lastConditions();
			if ($kept !== null && $conditions !== null) {
				$kept[$node][] = [
					$conditions,
					$generation,
					$value,
					$questions->lastCut(),
					$questions->lastTaint(),
				];
			}
		}

		[$settled] = $questions->leave();
		$cut = $questions->lastCut();
		$taint = $questions->lastTaint();
		sort($cut);
		sort($taint);
		$log[] = [$value, $cut, $taint, $settled];

		return $value;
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
