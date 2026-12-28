<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\OpenQuestions;
use OriPhpstan\Trace\Support\QuestionMemo;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;
use function count;

final class QuestionMemoTest extends BaseTestCase
{

	public function testAValueComputedWithNoQuestionCutIsKeptForTheProcess(): void
	{
		$questions = new OpenQuestions();
		$memo = new QuestionMemo($questions);
		$computed = 0;
		$compute = static function () use (&$computed): int {
			return ++$computed;
		};

		self::assertSame(1, $memo->remember('v', $compute));
		self::assertSame(1, $memo->remember('v', $compute));
		self::assertSame(1, $computed);
	}

	public function testAValueComputedWithAQuestionCutHoldsOnlyWhereTheQuestionIsCutAndAsksItAgain(): void
	{
		$questions = new OpenQuestions();
		$memo = new QuestionMemo($questions);
		$computed = 0;
		$compute = static function () use ($questions, &$computed): int {
			$questions->ask('a');

			return ++$computed;
		};

		$questions->enter('a');
		self::assertSame(1, $memo->remember('v', $compute));
		self::assertSame(1, $questions->cuts());
		self::assertSame(1, $memo->remember('v', $compute));
		self::assertSame(2, $questions->cuts());
		self::assertSame([true, ['a' => true]], $questions->leave());

		self::assertSame(2, $memo->remember('v', $compute));
		self::assertSame(2, $computed);
	}

	/**
	 * A value computed with a guard cut is provisional while the guard is open, without making the guard's asker
	 * provisional, and computed again once it closes; an asker before its cycle was known is asked again too.
	 */
	public function testAValueComputedWithAGuardCutHoldsOnlyWhileTheGuardIsOpen(): void
	{
		$questions = new OpenQuestions();
		$memo = new QuestionMemo($questions);
		$computed = 0;
		$compute = static function () use ($questions, &$computed): int {
			$questions->guard('g');

			return ++$computed;
		};

		$questions->enter('outer');
		$questions->enterGuard('g');
		self::assertSame(1, $memo->remember('v', $compute));
		self::assertSame(1, $memo->remember('v', $compute));
		self::assertTrue($questions->leave()[0]);
		self::assertSame(2, $memo->remember('v', $compute));
		self::assertTrue($questions->leave()[0]);
		self::assertSame(2, $memo->remember('v', $compute));
		self::assertSame(2, $computed);
	}

	public function testTakingAProvisionalValueMakesTheAskerProvisional(): void
	{
		$questions = new OpenQuestions();
		$memo = new QuestionMemo($questions);
		$questions->enter('outer');
		$compute = static function () use ($questions): string {
			$questions->taint();

			return 'provisional';
		};
		$memo->remember('cycle', $compute);
		$questions->enter('asker');
		self::assertSame('provisional', $memo->remember('cycle', static fn (): string => self::other()));
		self::assertFalse($questions->leave()[0]);
		self::assertFalse($questions->leave()[0]);
	}

	public function testAValueDuringWhichACycleGrewIsComputedAgainWithTheCycleKnown(): void
	{
		$questions = new OpenQuestions();
		$memo = new QuestionMemo($questions);
		$computed = 0;
		$compute = static function () use ($questions, &$computed): int {
			self::findCycle($questions);

			return ++$computed;
		};
		$questions->enter('outer');
		self::assertSame(1, $memo->remember('v', $compute));
		self::assertSame(2, $memo->remember('v', $compute));
		self::assertSame(2, $memo->remember('v', $compute));
		$questions->leave();
	}

	/**
	 * A value computed with a question cut is kept beside the one computed with it not cut, for every later asker.
	 */
	public function testAValueIsKeptForEachWayItsQuestionsAreCut(): void
	{
		$questions = new OpenQuestions();
		$memo = new QuestionMemo($questions);
		$computed = 0;
		$compute = static function () use ($questions, &$computed): string {
			$computed++;

			return $questions->ask('a') ? 'cut' : 'answered';
		};
		for ($i = 0; $i < 2; $i++) {
			$questions->enter('a');
			self::assertSame('cut', $memo->remember('v', $compute));
			$questions->leave();
			self::assertSame('answered', $memo->remember('v', $compute));
		}

		self::assertSame(2, $computed);
	}

	/**
	 * With no question open, a provisional value is computed again at once: the cycle is known by then and its members
	 * are cut for each other, so no asker gets the value the order of the asks made.
	 */
	public function testAProvisionalValueComputedWithNoQuestionOpenIsComputedAgain(): void
	{
		$questions = new OpenQuestions();
		$memo = new QuestionMemo($questions);
		$computed = [];
		$value = $memo->remember('v', static function () use ($questions, &$computed): string {
			self::findCycle($questions);
			$computed[] = true;

			return count($computed) === 1 ? 'first' : 'again';
		});

		self::assertSame('again', $value);
		self::assertCount(2, $computed);
		self::assertTrue($questions->isIdle());
	}

	private static function other(): string
	{
		return 'other';
	}

	private static function findCycle(OpenQuestions $questions): void
	{
		$questions->enter('a');
		if (!$questions->ask('b')) {
			$questions->enter('b');
			$questions->ask('a');
			$questions->leave();
		}

		$questions->leave();
	}

}
