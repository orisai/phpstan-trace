<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\Assumptions;
use OriPhpstan\Trace\Facts\CallEffect;
use OriPhpstan\Trace\Facts\ControlFlow;
use OriPhpstan\Trace\Facts\StoppingPoint;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node;
use PhpParser\Node\Expr\Clone_;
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
	private static function reaching(Node $body, ControlFlow $flow): array
	{
		$answers = [];
		foreach ((new NodeFinder())->findInstanceOf([$body], Echo_::class) as $echo) {
			$variable = $echo->exprs[0];
			if (!$variable instanceof Variable || !is_string($variable->name)) {
				continue;
			}

			$parts = [];
			$tier = Tier::CERTAIN;
			foreach ($flow->reachingWrites($variable, $variable->name)->getWrites() as $write) {
				$effect = $write->getEffect();
				$parts[] = $effect === null ? 'undefined' : $effect->getKind() . '@' . $effect->getPoint()->getLine();
				$tier = $write->getTier();
			}

			$answers[] = implode('|', $parts) . ' ' . self::tierName($tier);
		}

		return $answers;
	}

}
