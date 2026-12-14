<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use LogicException;
use OriPhpstan\Trace\Facts\Assumptions;
use OriPhpstan\Trace\Facts\ControlFlow;
use OriPhpstan\Trace\Facts\ReachingWrite;
use OriPhpstan\Trace\Facts\ReachingWrites;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Stmt\Echo_;
use PhpParser\NodeFinder;
use PHPUnit\Framework\TestCase;
use function array_map;
use function implode;

/**
 * Writes a consumer knows and the core cannot (what an include writes, a callee's by-reference promise) replace the
 * operation's own effects on the variable in the answers asked with them.
 */
final class AssumptionsTest extends TestCase
{

	use ParsesBodies;

	private const INCLUDE = '<?php
		$x = 1;
		include "a.php";
		echo $x;
	';

	public function testAnAssumedIncludeWritesAsAssumed(): void
	{
		$body = self::bodyOf(self::INCLUDE);
		$flow = VariableEffects::of($body)->flow();
		$include = self::first($body, Include_::class);
		$echo = self::first($body, Echo_::class);

		self::assertSame('write@2 mayWrite@3 possible', self::described($flow->reachingWrites($echo, 'x')));
		self::assertSame(
			'assumed@3 certain',
			self::described($flow->reachingWrites($echo, 'x', Assumptions::none()->with($include, 'x', Tier::CERTAIN))),
		);
		self::assertSame(
			'write@2 assumed@3 possible',
			self::described(
				$flow->reachingWrites($echo, 'x', Assumptions::none()->with($include, 'x', Tier::POSSIBLE)),
			),
		);
		self::assertSame(
			'write@2 certain',
			self::described($flow->reachingWrites($echo, 'x', Assumptions::none()->with($include, 'x', Tier::NEVER))),
		);
		self::assertSame(
			'write@2 mayWrite@3 possible',
			self::described($flow->reachingWrites($echo, 'x', Assumptions::none()->with($include, 'y', Tier::CERTAIN))),
			'an assumption about another variable leaves the include\'s own effect',
		);
		self::assertSame(
			Tier::CERTAIN,
			$flow->changedBetween(
				self::stmts($body)[0],
				$echo,
				'x',
				false,
				Assumptions::none()->with($include, 'x', Tier::CERTAIN),
			),
		);
		self::assertSame(
			Tier::NEVER,
			$flow->changedBetween(
				self::stmts($body)[0],
				$echo,
				'x',
				false,
				Assumptions::none()->with($include, 'x', Tier::NEVER),
			),
		);
		self::assertSame(Tier::POSSIBLE, $flow->changedBetween(self::stmts($body)[0], $echo, 'x'));
	}

	public function testAnAssumedByReferenceWriteReplacesTheCallsMayWrite(): void
	{
		$body = self::bodyOf('<?php
			if ($c) { $m = []; }
			preg_match($p, $s, $m);
			echo $m;
		');
		$flow = VariableEffects::of($body)->flow();
		$call = self::first($body, FuncCall::class);
		$echo = self::first($body, Echo_::class);
		self::assertSame('undefined write@2 mayWrite@3 possible', self::described($flow->reachingWrites($echo, 'm')));
		$certain = Assumptions::none()->with($call, 'm', Tier::CERTAIN);
		$written = $flow->reachingWrites($echo, 'm', $certain);
		self::assertSame('assumed@3 certain', self::described($written));
		self::assertSame(Tier::NEVER, $written->getUndefined());
		self::assertSame($call, $written->getWrites()[0]->getAssumedAt());
		self::assertNull($written->getWrites()[0]->getEffect());
	}

	public function testOneAssumptionsObjectAnswersEveryQueryWithOneComputation(): void
	{
		$code = '<?php $x = 1; include "a.php";';
		for ($line = 0; $line < 20; $line++) {
			$code .= "\necho \$x;";
		}

		$body = self::bodyOf($code);
		$flow = VariableEffects::of($body)->flow();
		$include = self::first($body, Include_::class);
		$assumptions = Assumptions::none()->with($include, 'x', Tier::CERTAIN);
		$echoes = (new NodeFinder())->findInstanceOf(self::stmts($body), Echo_::class);
		$before = ControlFlow::reachingComputed();
		foreach ($echoes as $echo) {
			self::assertSame('assumed@1 certain', self::described($flow->reachingWrites($echo, 'x', $assumptions)));
		}

		self::assertSame($before + 1, ControlFlow::reachingComputed());
		$flow->reachingWrites($echoes[0], 'x', Assumptions::none()->with($include, 'x', Tier::CERTAIN));
		self::assertSame($before + 2, ControlFlow::reachingComputed(), 'another object computes again');
		$flow->reachingWrites($echoes[0], 'x', Assumptions::none());
		$flow->reachingWrites($echoes[0], 'x');
		self::assertSame($before + 3, ControlFlow::reachingComputed(), 'no assumptions are the plain answer');
	}

	public function testAssumptionsAreImmutableAndDigestedByWhatTheyAssume(): void
	{
		$body = self::bodyOf(self::INCLUDE);
		$include = self::first($body, Include_::class);
		$none = Assumptions::none();
		$one = $none->with($include, 'x', Tier::CERTAIN);
		self::assertTrue($none->isEmpty());
		self::assertNull($none->tierAt($include, 'x'));
		self::assertSame(Tier::CERTAIN, $one->tierAt($include, 'x'));
		self::assertSame($one->digest(), Assumptions::none()->with($include, 'x', Tier::CERTAIN)->digest());
		self::assertNotSame($one->digest(), $none->with($include, 'x', Tier::POSSIBLE)->digest());
		self::assertNotSame($one->digest(), $one->with($include, 'y', Tier::NEVER)->digest());
	}

	public function testAnAssumptionMustNameAnOperationOfTheBody(): void
	{
		$body = self::bodyOf(self::INCLUDE);
		$flow = VariableEffects::of($body)->flow();
		$this->expectException(LogicException::class);
		$flow->reachingWrites(
			self::first($body, Echo_::class),
			'x',
			Assumptions::none()->with(self::stmts($body)[0], 'x', Tier::CERTAIN),
		);
	}

	public function testThroughsListTheModificationsAfterTheWriteTheyModify(): void
	{
		$body = self::bodyOf('<?php
			$seen = [];
			$seen[] = $x;
			if ($c) { $seen["k"] = 1; }
			echo $seen;
			$new[] = 1;
			echo $new;
		');
		$flow = VariableEffects::of($body)->flow();
		[$first, $second] = (new NodeFinder())->findInstanceOf(self::stmts($body), Echo_::class);
		self::assertSame('write@2 certain', self::described($flow->reachingWrites($first, 'seen')));
		$throughs = $flow->reachingWrites($first, 'seen', null, true);
		self::assertSame('write@2 writeThrough@3 writeThrough@4 possible', self::described($throughs));
		self::assertSame([false, true, true], array_map(
			static fn (ReachingWrite $write): bool => $write->isThrough(),
			$throughs->getWrites(),
		));
		self::assertSame('writeThrough@6 certain', self::described($flow->reachingWrites($second, 'new')));
		self::assertSame('writeThrough@6 certain', self::described($flow->reachingWrites($second, 'new', null, true)));
	}

	public function testWithThroughsTheOnlyBaseWriteOnEveryPathIsCertain(): void
	{
		$body = self::bodyOf('<?php
			$seen = [];
			$seen[] = $x;
			if ($c) { $seen["k"] = 1; }
			echo $seen;
			if ($c) { $maybe = []; }
			$maybe[] = 1;
			echo $maybe;
			foreach ($rows as $row) { $built[] = $row; }
			$built[] = 0;
			echo $built;
			if ($c) { $two = 1; } else { $two = 2; }
			$two[] = 3;
			echo $two;
		');
		$flow = VariableEffects::of($body)->flow();
		$tiers = [];
		foreach ((new NodeFinder())->findInstanceOf(self::stmts($body), Echo_::class) as $echo) {
			$variable = $echo->exprs[0];
			self::assertInstanceOf(Node\Expr\Variable::class, $variable);
			self::assertIsString($variable->name);
			$parts = [];
			foreach ($flow->reachingWrites($echo, $variable->name, null, true)->getWrites() as $write) {
				$effect = $write->getEffect();
				$parts[] = ($effect !== null ? $effect->getKind() . '@' . $effect->getPoint()->getLine() : 'undefined')
					. ' ' . ($write->getTier() === Tier::CERTAIN ? 'certain' : 'possible');
			}

			$tiers[] = implode(', ', $parts);
		}

		self::assertSame(
			[
				'write@2 certain, writeThrough@3 possible, writeThrough@4 possible',
				'write@6 possible, writeThrough@7 possible',
				'writeThrough@9 possible, writeThrough@10 possible',
				'write@12 possible, write@12 possible, writeThrough@13 possible',
			],
			$tiers,
		);
	}

	public function testABindingIsTheReachingWriteNamingItsLine(): void
	{
		$body = self::bodyOf('<?php function f() {
			$bound = "ok";
			$alias = &$bound;
			$alias = 1;
			echo $bound;
			static $kept;
			echo $kept;
			global $shared;
			echo $shared;
		}');
		$flow = VariableEffects::of($body)->flow();
		$echoes = (new NodeFinder())->findInstanceOf(self::stmts($body), Echo_::class);
		$described = [];
		foreach (['bound', 'kept', 'shared'] as $index => $name) {
			$reaching = $flow->reachingWrites($echoes[$index], $name);
			$effect = $reaching->getEffects()[0];
			$described[] = self::described($reaching) . ' ' . $effect->getReason()->getKind() . ' partial '
				. implode(',', array_map(static fn ($reason): string => $reason->getKind(), $reaching->getPartial()));
		}

		self::assertSame(
			[
				'bind@3 possible referenced partial reference',
				'exposed@6 possible static partial reference',
				'exposed@8 possible global partial reference',
			],
			$described,
		);
	}

	private static function described(ReachingWrites $reaching): string
	{
		$tier = Tier::CERTAIN;
		$parts = [];
		foreach ($reaching->getWrites() as $write) {
			$tier = $write->getTier();
			$effect = $write->getEffect();
			$assumed = $write->getAssumedAt();
			$parts[] = $effect !== null
				? $effect->getKind() . '@' . $effect->getPoint()->getLine()
				: ($assumed !== null ? 'assumed@' . $assumed->getStartLine() : 'undefined');
		}

		return implode(' ', $parts) . ' ' . ($tier === Tier::CERTAIN ? 'certain' : 'possible');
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
	 * @return list<Node\Stmt>
	 */
	private static function stmts(Node\FunctionLike $body): array
	{
		$stmts = [];
		foreach ($body->getStmts() ?? [] as $stmt) {
			$stmts[] = $stmt;
		}

		return $stmts;
	}

}
