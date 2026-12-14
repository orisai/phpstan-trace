<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use LogicException;
use OriPhpstan\Trace\Facts\ArgumentScope;
use OriPhpstan\Trace\Facts\CallScope;
use OriPhpstan\Trace\Facts\StoppingPoint;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Print_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\Echo_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\While_;
use PhpParser\NodeFinder;
use PHPUnit\Framework\TestCase;
use function array_map;
use function implode;

/**
 * The scope tier's answers depend only on what was fed: never on the order, a disagreement joins to POSSIBLE, feeding
 * refines only what the syntax tier left possible.
 */
final class ScopeFactsTest extends TestCase
{

	use ParsesBodies;

	private const CODE = '<?php
		$m = 0;
		f($m);
		if ($c) { stop(); }
		echo $m;
	';

	public function testNothingFedAnswersAsTheSyntaxTier(): void
	{
		$effects = VariableEffects::of(self::bodyOf(self::CODE));
		$scope = $effects->scope();
		self::assertSame($scope, $effects->scope(), 'kept with the facts');
		self::assertFalse($scope->isScoped());
		self::assertSame(self::described($effects->effects()), self::described($scope->effects()));
		$echo = self::echo($effects);
		self::assertSame(
			self::writes($effects->flow()->reachingWrites($echo, 'm')->getEffects()),
			self::writes($scope->flow()->reachingWrites($echo, 'm')->getEffects()),
		);
	}

	public function testTheAnswerDoesNotDependOnTheOrderOfFeeding(): void
	{
		$byValue = new CallScope(true, Tier::CERTAIN, [0 => new ArgumentScope(Tier::CERTAIN, Tier::NEVER, false)]);
		$never = new CallScope(true, Tier::NEVER, []);
		$digests = [];
		$answers = [];
		foreach ([[0, 1], [1, 0]] as $order) {
			$effects = VariableEffects::of(self::bodyOf(self::CODE));
			[$f, $stop] = $effects->calls();
			$feeds = [[$f, $byValue], [$stop, $never]];
			foreach ($order as $index) {
				$effects->scope()->feedCall($feeds[$index][0], $feeds[$index][1]);
			}

			$effects->scope()->feedCall($f, $byValue);
			$digests[] = $effects->scope()->digest();
			$answers[] = self::writes(
				$effects->scope()->flow()->reachingWrites(self::echo($effects), 'm')->getEffects(),
			);
		}

		self::assertSame($digests[0], $digests[1]);
		self::assertSame([['write@2'], ['write@2']], $answers);
	}

	public function testADisagreementJoinsToPossibleWithAReason(): void
	{
		$effects = VariableEffects::of(self::bodyOf(self::CODE));
		[$f, $stop] = $effects->calls();
		$scope = $effects->scope();
		$scope->feedCall(
			$f,
			new CallScope(true, Tier::CERTAIN, [0 => new ArgumentScope(Tier::CERTAIN, Tier::NEVER, false)]),
		);
		$before = $scope->digest();
		$scope->feedCall(
			$f,
			new CallScope(true, Tier::CERTAIN, [0 => new ArgumentScope(Tier::NEVER, Tier::CERTAIN, true)]),
		);
		$joined = $scope->callAt($f->getNode());
		self::assertNotNull($joined);
		self::assertNotSame($before, $scope->digest());
		self::assertNotNull($joined->getReason());
		self::assertSame(CallScope::DISAGREEMENT, $joined->getReason()->getKind());
		$argument = $joined->getArgument(0);
		self::assertNotNull($argument);
		self::assertSame(
			[Tier::POSSIBLE, Tier::POSSIBLE, false],
			[$argument->getRead(), $argument->getWrite(), $argument->hasOutType()],
		);
		self::assertSame(
			['write@2', 'mayWrite@3'],
			self::writes($scope->flow()->reachingWrites(self::echo($effects), 'm')->getEffects()),
		);

		$scope->feedCall($stop, new CallScope(true, Tier::NEVER, []));
		$scope->feedCall($stop, new CallScope(false, Tier::CERTAIN, []));
		$stopAnswer = $scope->callAt($stop->getNode());
		self::assertNotNull($stopAnswer);
		self::assertSame([false, Tier::POSSIBLE], [$stopAnswer->isResolved(), $stopAnswer->getReturns()]);
		self::assertSame(
			[StoppingPoint::END],
			array_map(static fn (StoppingPoint $stop): string => $stop->getKind(), $scope->flow()->stoppingPoints()),
		);
	}

	public function testAWriteBackIsKeptWhicheverIsFedFirst(): void
	{
		$byReference = new CallScope(true, Tier::CERTAIN, [
			0 => new ArgumentScope(
				Tier::CERTAIN,
				Tier::POSSIBLE,
				false,
				ArgumentScope::READS_ARGUMENT,
			),
		]);
		$digests = [];
		foreach ([true, false] as $callFirst) {
			$effects = VariableEffects::of(self::bodyOf(self::CODE));
			[$f] = $effects->calls();
			$value = $f->getArguments()[0]->value;
			self::assertInstanceOf(Variable::class, $value);
			$scope = $effects->scope();
			if ($callFirst) {
				$scope->feedCall($f, $byReference);
			}

			$scope->feedWriteBack($value);
			$scope->feedWriteBack(new Variable('m'));
			self::assertTrue($scope->isScoped());
			if (!$callFirst) {
				$scope->feedCall($f, $byReference);
			}

			$argument = $scope->callAt($f->getNode()) !== null ? $scope->callAt($f->getNode())->getArgument(0) : null;
			self::assertNotNull($argument);
			self::assertSame(
				[true, true, ArgumentScope::READS_ARGUMENT, null],
				[
					$argument->isWrittenBack(),
					$argument->isByReference(),
					$argument->getPassing(),
					$argument->getOutTypeSource(),
				],
			);
			$digests[] = $scope->digest();
		}

		self::assertSame($digests[0], $digests[1]);
		$joined = (new ArgumentScope(Tier::CERTAIN, Tier::NEVER, false, ArgumentScope::BY_VALUE))
			->join(
				new ArgumentScope(Tier::NEVER, Tier::CERTAIN, true, ArgumentScope::CREATES_VARIABLE, 'paramOut', true),
			);
		self::assertSame(
			[null, null, true, false],
			[$joined->getPassing(), $joined->getOutTypeSource(), $joined->isWrittenBack(), $joined->hasOutType()],
		);
	}

	public function testCompletingChangesNoAnswer(): void
	{
		$effects = VariableEffects::of(self::bodyOf(self::CODE));
		$scope = $effects->scope();
		$digest = $scope->digest();
		self::assertFalse($scope->isComplete());
		$scope->complete();
		self::assertTrue($scope->isComplete());
		self::assertFalse($scope->isScoped());
		self::assertSame($digest, $scope->digest());
	}

	public function testFeedingRefinesOnlyWhatTheSyntaxTierLeftPossible(): void
	{
		$effects = VariableEffects::of(self::bodyOf('<?php $o = clone($x, $p); compact("a");'));
		foreach ($effects->calls() as $call) {
			$effects->scope()->feedCall(
				$call,
				new CallScope(true, Tier::CERTAIN, [
					0 => new ArgumentScope(Tier::NEVER, Tier::CERTAIN, true),
					1 => new ArgumentScope(Tier::NEVER, Tier::CERTAIN, true),
				]),
			);
		}

		self::assertSame(self::described($effects->effects()), self::described($effects->scope()->effects()));
	}

	public function testANeverCallEndsItsPathAndAConditionIsKept(): void
	{
		$body = self::bodyOf(self::CODE);
		$effects = VariableEffects::of($body);
		[, $stop] = $effects->calls();
		$scope = $effects->scope();
		$scope->feedCall($stop, new CallScope(true, Tier::NEVER, []));
		self::assertSame(
			[StoppingPoint::END, StoppingPoint::NEVER_CALL],
			array_map(static fn (StoppingPoint $stop): string => $stop->getKind(), $scope->flow()->stoppingPoints()),
		);
		self::assertSame(Tier::CERTAIN, $effects->flow()->reaches($stop->getNode(), self::echo($effects)));
		self::assertSame(Tier::NEVER, $scope->flow()->reaches($stop->getNode(), self::echo($effects)));
		self::assertSame(
			Tier::POSSIBLE,
			$scope->flow()->reaches($body->stmts[0] ?? $stop->getNode(), self::echo($effects)),
		);

		$if = (new NodeFinder())->findFirstInstanceOf([$body], If_::class);
		self::assertNotNull($if);
		$digest = $scope->digest();
		$scope->feedCondition($if->cond, true);
		self::assertSame(Tier::CERTAIN, $scope->conditionAt($if->cond));
		self::assertNotSame($digest, $scope->digest());
		$scope->feedCondition($if->cond, false);
		self::assertSame(Tier::POSSIBLE, $scope->conditionAt($if->cond));
	}

	public function testANeverCallInATryEndsItsPathToo(): void
	{
		$effects = VariableEffects::of(self::bodyOf('<?php
			$m = 0;
			try { stop($m); $m = 1; } catch (E $e) {}
			echo $m;
		'));
		[$stop] = $effects->calls();
		$scope = $effects->scope();
		$scope->feedCall(
			$stop,
			new CallScope(true, Tier::NEVER, [0 => new ArgumentScope(Tier::CERTAIN, Tier::NEVER, false)]),
		);
		self::assertSame(Tier::NEVER, $scope->flow()->reaches($stop->getNode(), self::echo($effects)));
		self::assertSame(Tier::CERTAIN, $effects->flow()->reaches($stop->getNode(), self::echo($effects)));
		self::assertSame(
			['write@2'],
			self::writes($scope->flow()->reachingWrites(self::echo($effects), 'm')->getEffects()),
		);
	}

	public function testALoopThatSurelyRunsKeepsItsConditionsFirstEvaluation(): void
	{
		$body = self::bodyOf('<?php
			$x = 0;
			$f = true;
			while ($f || $x < 1) {
				$f = false;
				$x = 1;
			}
			echo $x;
		');
		$effects = VariableEffects::of($body);
		$while = (new NodeFinder())->findFirstInstanceOf([$body], While_::class);
		self::assertNotNull($while);
		self::assertTrue($effects->scope()->knowsLoop($while));
		self::assertFalse($effects->scope()->knowsLoop($while->cond));
		$effects->scope()->feedLoop($while, true);
		$read = (new NodeFinder())->findFirst([$while->cond], static fn ($node): bool => $node instanceof Variable
				&& $node->name === 'x');
		self::assertInstanceOf(Variable::class, $read);
		$flow = $effects->scope()->flow();
		self::assertSame(['write@2', 'write@6'], self::writes($flow->reachingWrites($read, 'x')->getEffects()));
		self::assertSame(['write@6'], self::writes($flow->reachingWrites(self::echo($effects), 'x')->getEffects()));
		self::assertSame(Tier::POSSIBLE, $flow->reaches($body->stmts[1] ?? $read, $read));
		self::assertSame(Tier::POSSIBLE, $flow->ranBefore($read, self::echo($effects)));
		self::assertSame(Tier::CERTAIN, $flow->changedBetween($body->stmts[1] ?? $read, self::echo($effects), 'x'));
		self::assertSame(
			Tier::POSSIBLE,
			$effects->flow()->changedBetween($body->stmts[1] ?? $read, self::echo($effects), 'x'),
		);
		self::assertSame(Tier::CERTAIN, $effects->scope()->loopAt($while));
	}

	public function testANeverCallInADeadArmEndsNothing(): void
	{
		$body = self::bodyOf('<?php
			$m = 0;
			if ($c) { stop(); $m = 1; }
			echo $m;
		');
		$effects = VariableEffects::of($body);
		[$stop] = $effects->calls();
		$if = (new NodeFinder())->findFirstInstanceOf([$body], If_::class);
		self::assertNotNull($if);
		$scope = $effects->scope();
		$scope->feedCall($stop, new CallScope(true, Tier::NEVER, []));
		$scope->feedCondition($if->cond, false);
		self::assertSame(
			['write@2'],
			self::writes($scope->flow()->reachingWrites(self::echo($effects), 'm')->getEffects()),
		);
		$stops = [];
		foreach ($scope->flow()->stoppingPoints() as $stopping) {
			$stops[] = $stopping->getKind() . ' ' . $stopping->getRuns();
		}

		self::assertSame(
			[StoppingPoint::END . ' ' . Tier::CERTAIN, StoppingPoint::NEVER_CALL . ' ' . Tier::NEVER],
			$stops,
		);
		self::assertSame(Tier::CERTAIN, $scope->flow()->ranBefore($body->stmts[0] ?? $if, self::echo($effects)));
		self::assertSame(Tier::NEVER, $scope->flow()->runs($stop->getNode()));
		self::assertSame(Tier::POSSIBLE, $effects->flow()->runs($stop->getNode()));
		self::assertSame(Tier::CERTAIN, $scope->flow()->runs(self::echo($effects)));
		$scope->feedCondition($if->cond, true);
		self::assertSame(Tier::POSSIBLE, $scope->flow()->runs($stop->getNode()));
	}

	/**
	 * @return iterable<string, array{string, list<string>}>
	 */
	public static function provideNeverCallsInATry(): iterable
	{
		yield 'a catch of any class' => [
			'catch (Throwable $e)',
			[
				'end caught never runs possible',
				'neverCall caught possible runs certain',
				'catch possible write@4',
				'finally possible write@4',
				'exit write@4,write@12',
			],
		];

		yield 'a catch of a class' => [
			'catch (LogicException $e)',
			[
				'end caught never runs possible',
				'neverCall caught possible runs certain',
				'catch possible write@4',
				'finally possible write@4',
				'exit write@4,write@12',
			],
		];
	}

	/**
	 * @param list<string> $expected
	 *
	 * @dataProvider provideNeverCallsInATry
	 */
	public function testANeverCallExitsOrThrowsAnyClassToTheCatchesAround(string $catch, array $expected): void
	{
		$body = self::bodyOf('<?php
			$m = 0;
			try {
				$m = 1;
				stop();
				$m = 2;
			} ' . $catch . ' {
				echo $m;
			} finally {
				print $m;
			}
			$m = 3;
		');
		$effects = VariableEffects::of($body);
		[$stop] = $effects->calls();
		$scope = $effects->scope();
		$scope->feedCall($stop, new CallScope(true, Tier::NEVER, []));
		$flow = $scope->flow();
		$print = (new NodeFinder())->findFirstInstanceOf([$body], Print_::class);
		self::assertNotNull($print);
		$answers = [];
		foreach ($flow->stoppingPoints() as $stopping) {
			$answers[] = $stopping->getKind() . ' caught ' . self::tier($stopping->getCaught())
				. ' runs ' . self::tier($stopping->getRuns());
		}

		$answers[] = 'catch ' . self::tier($flow->runs(self::echo($effects))) . ' '
			. implode(',', self::writes($flow->reachingWrites(self::echo($effects), 'm')->getEffects()));
		$answers[] = 'finally ' . self::tier($flow->runs($print)) . ' '
			. implode(',', self::writes($flow->reachingWrites($print, 'm')->getEffects()));
		$answers[] = 'exit ' . implode(',', self::writes($flow->reachingWritesAtExit('m')->getEffects()));
		self::assertSame($expected, $answers);
	}

	public function testOnlyTheBodysOwnNodesAreFed(): void
	{
		$effects = VariableEffects::of(self::bodyOf('<?php $f = function () { g(); };'));
		self::assertSame([], $effects->calls());
		$inner = (new NodeFinder())->findFirstInstanceOf([$effects->getNode()], FuncCall::class);
		self::assertNotNull($inner);
		self::assertNull($effects->scope()->callOf($inner));
		$this->expectException(LogicException::class);
		$effects->scope()->feedCondition(new Variable('c'), true);
	}

	private static function tier(int $tier): string
	{
		return [Tier::NEVER => 'never', Tier::POSSIBLE => 'possible', Tier::CERTAIN => 'certain'][$tier] ?? '?';
	}

	private static function echo(VariableEffects $effects): Echo_
	{
		$echo = (new NodeFinder())->findFirstInstanceOf([$effects->getNode()], Echo_::class);
		self::assertNotNull($echo);

		return $echo;
	}

	/**
	 * @param list<VariableEffect> $effects
	 * @return list<string>
	 */
	private static function writes(array $effects): array
	{
		return array_map(
			static fn (VariableEffect $effect): string => $effect->getKind() . '@' . $effect->getPoint()->getLine(),
			$effects,
		);
	}

	/**
	 * @param list<VariableEffect> $effects
	 * @return list<string>
	 */
	private static function described(array $effects): array
	{
		return array_map(static fn (VariableEffect $effect): string => self::describe($effect), $effects);
	}

}
