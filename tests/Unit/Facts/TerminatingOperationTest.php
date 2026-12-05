<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\Assumptions;
use OriPhpstan\Trace\Facts\CallEffect;
use OriPhpstan\Trace\Facts\ControlFlow;
use OriPhpstan\Trace\Facts\ReachingWrite;
use OriPhpstan\Trace\Facts\StoppingPoint;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\Echo_;
use PhpParser\NodeFinder;
use PHPUnit\Framework\TestCase;
use function array_map;
use function implode;
use function is_string;

final class TerminatingOperationTest extends TestCase
{

	use ParsesBodies;

	public function testACloneStatedAsThrowingEndsThePathAndACatchTakesIt(): void
	{
		$body = self::bodyOf('<?php function f($form) {
			$x = 1;
			try {
				$x = 2;
				$copy = clone $form;
				$x = 3;
			} catch (NotImplementedException $e) {
				echo $x;
			}
			echo $x;
			$copy->add();
		}', true);
		$facts = VariableEffects::of($body);
		$clone = self::first($body, Clone_::class);
		$assumptions = Assumptions::none()->withCall(
			$clone,
			CallEffect::unknown()->terminating('NotImplementedException'),
		);

		self::assertSame(
			['end@1 caught never runs possible', 'throw@5 caught certain runs possible NotImplementedException'],
			self::stops($facts->flow($assumptions)),
		);
		self::assertSame(
			['write@2|write@4 possible', 'write@2|write@4 possible'],
			self::reaching($body, $facts->flow($assumptions)),
		);
		self::assertSame(
			['write@2|write@4|write@6 possible', 'write@2|write@4|write@6 possible'],
			self::reaching($body, $facts->flow()),
		);
		self::assertSame(Tier::POSSIBLE, $facts->flow($assumptions)->runs(self::first($body, MethodCall::class)));
		self::assertSame(Tier::CERTAIN, $facts->flow()->runs(self::first($body, MethodCall::class)));
		self::assertSame(
			[],
			$facts->objects($assumptions)->identitiesAt('copy', self::first($body, MethodCall::class))->objects(),
		);
	}

	public function testAnIncludeOrACallStatedAsTerminatingEndsThePathAnywhere(): void
	{
		$body = self::bodyOf('<?php function f($o) {
			$x = 1;
			if ($o) {
				include "x.php";
				$x = 2;
			} else {
				$o->stop();
				$x = 3;
			}
			echo $x;
		}');
		$facts = VariableEffects::of($body);
		$assumptions = Assumptions::none()
			->withCall(self::first($body, Include_::class), CallEffect::unknown()->terminating('RuntimeException'))
			->withCall(self::first($body, MethodCall::class), CallEffect::unknown()->terminating());

		self::assertSame(
			[
				'end@1 caught never runs never',
				'throw@4 caught never runs possible RuntimeException',
				'neverCall@7 caught never runs possible',
			],
			self::stops($facts->flow($assumptions)),
		);
		self::assertSame(Tier::NEVER, $facts->flow($assumptions)->runs(self::first($body, Echo_::class)));
		self::assertSame(
			Tier::NEVER,
			$facts->scope()->flow(false, $assumptions)->runs(self::first($body, Echo_::class)),
		);
		self::assertSame(Tier::CERTAIN, $facts->scope()->flow(false)->runs(self::first($body, Echo_::class)));
	}

	public function testAnExitIsNeverCaughtAndRunsNoFinally(): void
	{
		$body = self::bodyOf('<?php function f() {
			$x = 1;
			try {
				$x = 2;
				stop();
				$x = 3;
			} catch (Throwable $e) {
				echo $x;
			} finally {
				echo $x;
			}
			echo $x;
		}');
		$facts = VariableEffects::of($body);
		$call = self::first($body, FuncCall::class);
		$exits = Assumptions::none()->withCall($call, CallEffect::unknown()->exiting());
		$neverReturns = Assumptions::none()->withCall($call, CallEffect::unknown()->terminating());

		self::assertSame(
			['end@1 caught never runs possible', 'exit@5 caught never runs possible'],
			self::stops($facts->flow($exits)),
		);
		self::assertSame(
			['write@2 certain', 'write@2 certain', 'write@2 certain'],
			self::reaching($body, $facts->flow($exits)),
		);
		self::assertSame(
			['write@4 certain'],
			self::reachingAt($facts->flow($exits), 'x', $facts->flow($exits)->stoppingPoints()[1]),
		);
		self::assertSame(['write@2|write@4 possible'], self::reachingAtExit($facts->flow($exits), 'x'));
		self::assertSame(Tier::NEVER, $facts->flow($exits)->runs(self::nth($body, Assign::class, 2)));

		self::assertSame(
			['end@1 caught never runs possible', 'neverCall@5 caught possible runs possible'],
			self::stops($facts->flow($neverReturns)),
		);
		self::assertSame(
			['write@2|write@4 possible', 'write@2|write@4 possible', 'write@2|write@4 possible'],
			self::reaching($body, $facts->flow($neverReturns)),
		);
	}

	public function testANeverReturningOperationOfUnknownEndingIsCaughtPossiblyEvenByThrowable(): void
	{
		$body = self::bodyOf('<?php function f($o) {
			$x = 1;
			try {
				$x = 2;
				$o->stop();
			} catch (Throwable $e) {
				echo $x;
			}
			echo $x;
		}');
		$facts = VariableEffects::of($body);
		$assumptions = Assumptions::none()
			->withCall(self::first($body, MethodCall::class), CallEffect::unknown()->terminating());

		self::assertSame(
			['end@1 caught never runs possible', 'neverCall@5 caught possible runs possible'],
			self::stops($facts->flow($assumptions)),
		);
		self::assertSame(
			['write@2|write@4 possible', 'write@2|write@4 possible'],
			self::reaching($body, $facts->flow($assumptions)),
		);
	}

	public function testAStatementWithoutAClassOrNotTerminatingChangesNothing(): void
	{
		$body = self::bodyOf('<?php function f($form) {
			$copy = clone $form;
			echo $copy;
		}');
		$facts = VariableEffects::of($body);
		$assumptions = Assumptions::none()->withCall(self::first($body, Clone_::class), CallEffect::unknown());

		self::assertSame($facts->flow(), $facts->flow($assumptions));
		self::assertSame(['end@1 caught never runs certain'], self::stops($facts->flow($assumptions)));
	}

	/**
	 * @template T of Node
	 * @param class-string<T> $class
	 * @return T
	 */
	private static function first(Node $body, string $class): Node
	{
		$found = (new NodeFinder())->findFirstInstanceOf([$body], $class);
		self::assertNotNull($found);

		return $found;
	}

	/**
	 * @template T of Node
	 * @param class-string<T> $class
	 * @return T
	 */
	private static function nth(Node $body, string $class, int $index): Node
	{
		$found = (new NodeFinder())->findInstanceOf([$body], $class)[$index] ?? null;
		self::assertInstanceOf($class, $found);

		return $found;
	}

	/**
	 * @return list<string>
	 */
	private static function stops(ControlFlow $flow): array
	{
		return array_map(
			static fn (StoppingPoint $stop): string => $stop->getKind() . '@' . $stop->getNode()->getStartLine()
				. ' caught ' . self::tierName($stop->getCaught())
				. ' runs ' . self::tierName($stop->getRuns())
				. ($stop->getThrown() !== null ? ' ' . $stop->getThrown() : ''),
			$flow->stoppingPoints(),
		);
	}

	/**
	 * @return list<string>
	 */
	private static function reachingAt(ControlFlow $flow, string $name, StoppingPoint $stop): array
	{
		return [self::writes($flow->reachingWritesAtStop($stop, $name)->getWrites())];
	}

	/**
	 * @return list<string>
	 */
	private static function reachingAtExit(ControlFlow $flow, string $name): array
	{
		return [self::writes($flow->reachingWritesAtExit($name)->getWrites())];
	}

	/**
	 * @param list<ReachingWrite> $writes
	 */
	private static function writes(array $writes): string
	{
		$parts = [];
		$tier = Tier::CERTAIN;
		foreach ($writes as $write) {
			$effect = $write->getEffect();
			$parts[] = $effect === null ? 'undefined' : $effect->getKind() . '@' . $effect->getPoint()->getLine();
			$tier = $write->getTier();
		}

		return $parts === [] ? '' : implode('|', $parts) . ' ' . self::tierName($tier);
	}

	/**
	 * @return list<string>
	 */
	private static function reaching(Node $body, ControlFlow $flow): array
	{
		$answers = [];
		foreach ((new NodeFinder())->findInstanceOf([$body], Echo_::class) as $echo) {
			$variable = $echo->exprs[0];
			if (!$variable instanceof Variable || !is_string($variable->name)) {
				continue;
			}

			$answers[] = self::writes($flow->reachingWrites($variable, $variable->name)->getWrites());
		}

		return $answers;
	}

}
