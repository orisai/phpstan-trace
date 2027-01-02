<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use LogicException;
use OriPhpstan\Trace\Facts\Assumptions;
use OriPhpstan\Trace\Facts\ControlFlow;
use OriPhpstan\Trace\Facts\ReachingWrites;
use OriPhpstan\Trace\Facts\StoppingPoint;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Facts\VariableEffectsBuilder;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\Echo_;
use PhpParser\NodeFinder;
use PHPUnit\Framework\TestCase;
use function array_map;
use function count;
use function implode;
use function is_string;

final class ControlFlowTest extends TestCase
{

	use ParsesBodies;

	public function testASequenceKeepsTheLastWrite(): void
	{
		self::assertSame(
			[
				'undefined certain',
				'write@2 certain',
				'update@3 certain',
				'unset@4 certain',
				'writeThrough@5 certain',
				'writeThrough@5 certain',
				'unset@7 certain',
			],
			self::reaching('echo $x;
				$x = 1; $x = 2; echo $x;
				$x .= "a"; echo $x;
				unset($x); echo $x;
				$x[] = 1; echo $x; $x["k"] = 2;
				echo $x;
				unset($x); unset($x["k"]); echo $x;'),
		);
	}

	public function testABranchJoinsTheWritesOfItsArms(): void
	{
		self::assertSame(
			['write@2|write@3|write@4 possible', 'write@2|write@3|write@4|write@6 possible', 'write@9 certain'],
			self::reaching('$x = 0;
				if ($a) { $x = 1; }
				elseif ($b) { $x = 2; }
				else { $x = 3; }
				echo $x;
				if ($c) { $x = 4; }
				echo $x;
				if ($d) { $x = 5; } else { $x = 6; }
				$x = 7; echo $x;'),
		);
	}

	public function testASwitchFallsThroughAndComparesInOrder(): void
	{
		self::assertSame(
			['write@3 certain', 'write@5 certain', 'write@4|write@5|write@7 possible'],
			self::reaching('$x = 0;
				switch ($s) {
					case $x = 1: echo $x;
					case 2: $x = 3; break;
					case 4: $x = 4; echo $x; break;
					default: $x = 5;
						$x = 6;
				}
				echo $x;'),
		);
	}

	public function testAMatchRunsOneArmAndThrowsWithoutADefault(): void
	{
		self::assertSame(
			['write@2|write@2 possible', 'write@2|write@2 possible'],
			self::reaching('$x = 0;
				$r = match ($s) { 1 => $x = 1, 2, 3 => $x = 2 };
				echo $x;
				try { $y = match ($t) { 1 => 1 }; } catch (\UnhandledMatchError $e) { echo $x; }'),
		);
	}

	public function testAWriteInALoopReachesItsHeadAndWhatFollows(): void
	{
		self::assertSame(
			['write@1|write@3 possible', 'write@1|write@3 possible', 'write@1|write@3 possible'],
			self::reaching('$x = 0;
				while ($x < 3) {
					echo $x; $x = $x + 1;
				}
				echo $x;
				echo $x;'),
		);
		self::assertSame(
			['write@1|write@2 possible', 'write@2 certain'],
			self::reaching('$x = 0;
				do { echo $x; $x = 1; } while ($c);
				echo $x;'),
		);
	}

	public function testAForConditionRunsBeforeEveryIteration(): void
	{
		self::assertSame(
			['write@1 certain', 'write@1 certain'],
			self::reaching('for ($x = 0; ($y = $x) < 3; $x++) {
				echo $y;
				if ($c) { $y = 9; continue; }
				echo $y;
			}', 'y'),
		);
	}

	public function testForeachWritesItsVariablesPerIteration(): void
	{
		self::assertSame(
			['write@2 certain', 'undefined|write@2 possible', 'write@1|write@2|write@4 possible'],
			self::reaching('$k = 0;
				foreach ($a as $k => $v) { echo $v; }
				echo $v;
				foreach ($b as $k) {}
				echo $k;', 'v', 'k'),
		);
	}

	public function testBreakAndContinueLeaveTheLoopsTheyName(): void
	{
		self::assertSame(
			['write@1|write@5|write@6 possible', 'write@1|write@4|write@5|write@6 possible'],
			self::reaching('$x = 0;
				while ($a) {
					while ($b) {
						$x = 1; if ($c) { break 2; }
						$x = 2; if ($d) { continue 2; }
						$x = 3; break;
					}
					echo $x;
				}
				echo $x;'),
		);
	}

	public function testATryContinuesInItsCatchesFromEveryPosition(): void
	{
		self::assertSame(
			['write@4 certain', 'write@6 certain', 'write@3|write@4|write@6 possible'],
			self::reaching('$x = null;
				try { $x = new A();
					$x = load();
				} catch (E $x) {
					echo $x;
				} catch (F $f) { $x = 6; echo $x; }
				echo $x;'),
		);
	}

	public function testAFinallyRunsOnEveryWayOut(): void
	{
		self::assertSame(
			['write@3|write@3 possible', 'write@1|write@3|write@3 possible'],
			self::reaching('$x = 0;
				foreach ($a as $i) {
					try { $x = 2; if ($c) { continue; } $x = 3; return; }
					finally { echo $x; }
				}
				echo $x;'),
		);
	}

	public function testAThrowIsCaughtByTheNameOfItsClass(): void
	{
		self::assertSame(
			['write@1 certain', 'write@1|write@4 possible'],
			self::reaching('$x = 0;
				try {
					try { throw new E(); } catch (E $e) { echo $x; }
					$x = 4; throw new F();
				} catch (G $g) { echo $x; }'),
		);
		$flow = VariableEffects::of(self::bodyOf('<?php function f() {
			try { throw new E(); } catch (E $e) {}
			try { throw new F(); } catch (G $e) {}
			try { throw $x; } catch (\Throwable $e) {}
			if ($c) { exit(1); }
			if ($d) { return; }
			throw new H();
		}'))->flow();
		self::assertSame(
			[
				'throw caught:certain runs:possible',
				'throw caught:possible runs:possible',
				'throw caught:certain runs:possible',
				'exit caught:never runs:possible',
				'return caught:never runs:possible',
				'throw caught:never runs:possible',
				'end caught:never runs:never',
			],
			array_map(
				static fn (StoppingPoint $point): string => $point->getKind() . ' caught:' . self::tierName(
					$point->getCaught(),
				)
					. ' runs:' . self::tierName($point->getRuns()),
				$flow->stoppingPoints(),
			),
		);
	}

	public function testShortCircuitedOperandsMayNotRun(): void
	{
		self::assertSame(
			[
				'undefined|write@1 possible',
				'undefined|write@1|write@2 possible',
				'undefined|write@1|write@2|write@3 possible',
				'undefined|write@1|write@2|write@3|write@4 possible',
				'undefined|write@1|write@2|write@3|write@4|write@5 possible',
			],
			self::reaching('$a && $x = 1; echo $x;
				$b || $x = 2; echo $x;
				$c ? $x = 3 : null; echo $x;
				$d ?? $x = 4; echo $x;
				$e?->m($x = 5); echo $x;'),
		);
		self::assertSame(
			['undefined|write@1 possible', 'write@3 certain'],
			self::reaching('$x ??= 1; echo $x;
				$x ??= 2;
				$x = 3; echo $x;'),
		);
	}

	public function testAnOperandVariableIsReadWhenTheOperationRuns(): void
	{
		self::assertSame(
			['write@1|mayWrite@1 possible', 'write@2 certain', 'write@3 certain', 'write@4 certain'],
			self::reachingReads('$x = 1; $s = $x . f($x);
				$x = 2; $s = $x + ($x = 2);
				$x = 3; $a[$x] = ($x = 3);
				$x = 4; $s = $a[$x][$x = 4];'),
		);
	}

	public function testAReferenceOrGotoMakesTheAnswerPartial(): void
	{
		self::assertSame(
			['write@2 possible'],
			self::reaching('$r = &$x;
				$x = 1; $r = 2; echo $x;'),
		);
		self::assertSame(
			['undefined|write@1|write@1 possible'],
			self::reaching('$x = 1; a: $x = 2;
				echo $x; goto a;'),
		);
		self::assertSame(
			['undefined|mayWrite@1 possible', 'undefined|mayWrite@1|mayWrite@2 possible'],
			self::reaching('preg_match($p, $s, $x); echo $x;
				extract($row); echo $x;'),
		);
	}

	public function testReachesRanBeforeAndChangedBetween(): void
	{
		$body = self::bodyOf('<?php function f($a, $c) {
			$a->m();
			if ($c) { $a = new A(); }
			$a->n();
			while ($c) { $a->o(); }
			return $a;
		}');
		$flow = VariableEffects::of($body)->flow();
		$calls = (new NodeFinder())->findInstanceOf($body->stmts ?? [], Node\Expr\MethodCall::class);
		[$m, $n, $o] = $calls;
		$new = (new NodeFinder())->findFirstInstanceOf($body->stmts ?? [], Node\Expr\Assign::class);
		self::assertNotNull($new);
		self::assertSame('certain', self::tierName($flow->reaches($m, $n)));
		self::assertSame('possible', self::tierName($flow->reaches($m, $o)));
		self::assertSame('never', self::tierName($flow->reaches($n, $m)));
		self::assertSame('possible', self::tierName($flow->reaches($o, $o)));
		self::assertSame('certain', self::tierName($flow->ranBefore($m, $n)));
		self::assertSame('possible', self::tierName($flow->ranBefore($new, $n)));
		self::assertSame('certain', self::tierName($flow->ranBefore($n, $o)));
		self::assertSame('possible', self::tierName($flow->changedBetween($m, $n, 'a')));
		self::assertSame('never', self::tierName($flow->changedBetween($n, $o, 'a')));
		self::assertSame('never', self::tierName($flow->changedBetween($m, $n, 'c')));
		self::assertSame(
			'certain',
			self::tierName($flow->changedBetween($body, $m, 'a')) === 'never' ? 'certain' : 'x',
		);
	}

	public function testTheWritesAtTheExitsNeedNoNodeToPointAt(): void
	{
		$body = self::bodyOf('<?php function f() {
			$x = 0;
			if ($a) { $x = 1; return; }
			if ($b) { $x = 2; throw new E(); }
			try { $x = 3; throw new F(); } catch (F $f) {}
			if ($c) { $x = 4; exit; }
			$x = 5;
		}');
		$flow = VariableEffects::of($body)->flow();
		self::assertSame(
			'write@2|write@3|write@5|write@6 possible',
			self::render($flow->reachingWritesAtExit('x'), $body->getStartLine()),
		);
		$stops = [];
		foreach ($flow->stoppingPoints() as $stop) {
			$stops[] = $stop->getKind() . ' ' . self::render(
				$flow->reachingWritesAtStop($stop, 'x'),
				$body->getStartLine(),
			);
		}

		self::assertSame(
			[
				'return write@2 certain',
				'throw write@3 certain',
				'throw write@4 certain',
				'exit write@5 certain',
				'end write@6 certain',
			],
			$stops,
		);
		self::assertSame(
			'undefined certain',
			self::render(VariableEffects::of(self::bodyOf('<?php $y = 1;'))->flow()->reachingWritesAtExit('x'), 0),
		);
		self::assertSame(
			'write@0 certain',
			self::render(VariableEffects::of(self::bodyOf('<?php $x = 1;'))->flow()->reachingWritesAtExit('x'), 1),
		);
		$this->expectException(LogicException::class);
		$flow->reachingWritesAtStop(new StoppingPoint(StoppingPoint::END, $body, 0, 0), 'x');
	}

	/**
	 * @dataProvider provideWhatRunsAfterAStop
	 */
	public function testAfterAStopRunsOnlyWhatItLeadsTo(string $code, string $expected): void
	{
		$body = self::bodyOf('<?php function f($c) { ' . $code . ' }');
		$flow = VariableEffects::of($body)->flow();
		$echo = (new NodeFinder())->findFirstInstanceOf($body->stmts ?? [], Echo_::class);
		self::assertNotNull($echo);
		self::assertSame($expected, self::tierName($flow->reaches($flow->stoppingPoints()[0]->getNode(), $echo)));
	}

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function provideWhatRunsAfterAStop(): iterable
	{
		yield 'return' => ['if ($c) { return; } echo 1;', 'never'];
		yield 'exit' => ['if ($c) { exit; } echo 1;', 'never'];
		yield 'throw' => ['if ($c) { throw new E(); } echo 1;', 'never'];
		yield 'caught' => ['try { throw new E(); } catch (E $e) { echo 1; }', 'certain'];
		yield 'finally after a return' => ['try { return; } finally { echo 1; }', 'certain'];
		yield 'finally after an exit' => ['try { exit; } finally { echo 1; }', 'never'];
	}

	public function testTheStructureIsBuiltOnceAndQueriesWalkNoSyntax(): void
	{
		$code = '<?php function f($a) { $x = 0; foreach ($a as $v) { if ($v) { $x = $v; } echo $x; } echo $x; }';
		$body = self::bodyOf($code);
		$visits = VariableEffectsBuilder::visits();
		$effects = VariableEffects::of($body);
		$built = VariableEffectsBuilder::visits() - $visits;
		self::assertGreaterThan(0, $built);
		$flow = $effects->flow();
		$computed = ControlFlow::reachingComputed();
		$echoes = (new NodeFinder())->findInstanceOf($body->stmts ?? [], Echo_::class);
		for ($query = 0; $query < 50; $query++) {
			foreach ($echoes as $echo) {
				$flow->reachingWrites($echo, 'x');
				$flow->reaches($echo, $echoes[1]);
				$flow->changedBetween($echoes[0], $echo, 'x');
			}
		}

		self::assertSame($built, VariableEffectsBuilder::visits() - $visits);
		self::assertSame($computed + 1, ControlFlow::reachingComputed());
		self::assertSame($flow, VariableEffects::of($body)->flow());
	}

	public function testAnAssumptionAboutAnotherVariableComputesNothingAgain(): void
	{
		$body = self::bodyOf('<?php function f() { $x = 0; $y = 0; g(); echo $x; }');
		$call = (new NodeFinder())->findFirstInstanceOf($body->stmts ?? [], FuncCall::class);
		$echo = (new NodeFinder())->findFirstInstanceOf($body->stmts ?? [], Echo_::class);
		self::assertNotNull($call);
		self::assertNotNull($echo);
		$flow = VariableEffects::of($body)->flow();
		$writes = $flow->reachingWrites($echo, 'x');
		$computed = ControlFlow::reachingComputed();

		self::assertEquals(
			$writes,
			$flow->reachingWrites($echo, 'x', Assumptions::none()->with($call, 'y', Tier::CERTAIN)),
		);
		self::assertSame($computed, ControlFlow::reachingComputed());
	}

	public function testVariablesTheSameWritesReachShareTheAnswer(): void
	{
		$body = self::bodyOf('<?php function f() { include "a.php"; echo 1; static $s; $z = 1; echo 2; }');
		[$first, $second] = (new NodeFinder())->findInstanceOf($body->stmts ?? [], Echo_::class);
		$flow = VariableEffects::of($body)->flow();

		$writes = $flow->reachingWrites($first, 'x');
		self::assertSame('undefined|mayWrite@0 possible', self::render($writes, $body->getStartLine()));
		self::assertSame($writes, $flow->reachingWrites($first, 'y'));
		self::assertSame($writes, $flow->reachingWrites($first, 'z'), 'nothing wrote it yet');
		self::assertNotSame($writes, $flow->reachingWrites($second, 'z'));
		self::assertNotSame($writes, $flow->reachingWrites($first, 's'), 'bound by reference');
		self::assertNotSame([], $flow->reachingWrites($first, 's')->getPartial());
		self::assertSame([], $writes->getPartial());
	}

	/**
	 * A script of many blocks and variables is asked about each variable twice: the answers a flow drops to stay small
	 * are computed again the same.
	 */
	public function testAFlowOfALargeBodyKeepsNotEveryAnswer(): void
	{
		$code = '';
		for ($i = 0; $i < 200; $i++) {
			$code .= "if (g($i)) { include 'part$i.php'; \$v$i = $i; }\n";
		}

		$body = self::bodyOf("<?php function f() {\n" . $code . 'echo 1; }');
		$echo = (new NodeFinder())->findFirstInstanceOf($body->stmts ?? [], Echo_::class);
		self::assertNotNull($echo);
		$includes = (new NodeFinder())->findInstanceOf($body->stmts ?? [], Include_::class);
		$flow = VariableEffects::of($body)->flow();
		$computed = ControlFlow::reachingComputed();
		$answers = [];
		for ($pass = 0; $pass < 2; $pass++) {
			for ($i = 0; $i < 200; $i++) {
				$answers[$pass][] = self::render($flow->reachingWrites($echo, "v$i"), $body->getStartLine());
				$answers[$pass][] = self::render(
					$flow->reachingWrites($includes[$i], "v$i"),
					$body->getStartLine(),
				);
			}
		}

		self::assertSame($answers[0], $answers[1]);
		self::assertGreaterThan($computed + 200, ControlFlow::reachingComputed(), 'some were dropped');
		self::assertGreaterThan(200, count($flow->reachingWrites($echo, 'v199')->getWrites()));
	}

	/**
	 * The writes reaching the variable each `echo $name;` prints, in order; with a second name, the echoes of it.
	 *
	 * @return list<string>
	 */
	private static function reaching(string $code, string $name = 'x', ?string $second = null): array
	{
		$body = self::bodyOf('<?php function f() {' . "\n" . $code . "\n}");
		$flow = VariableEffects::of($body)->flow();
		$answers = [];
		foreach ((new NodeFinder())->findInstanceOf($body->stmts ?? [], Echo_::class) as $echo) {
			$variable = $echo->exprs[0] ?? null;
			if (!$variable instanceof Variable || !is_string($variable->name)) {
				continue;
			}

			if ($variable->name !== $name && $variable->name !== $second) {
				continue;
			}

			$answers[] = self::answer($flow, $variable, $variable->name, $body->getStartLine());
		}

		return $answers;
	}

	/**
	 * The writes reaching each read of `$x` the code makes outside an echo, in the order of the reads' statements.
	 *
	 * @return list<string>
	 */
	private static function reachingReads(string $code): array
	{
		$body = self::bodyOf('<?php function f() {' . "\n" . $code . "\n}");
		$effects = VariableEffects::of($body);
		$answers = [];
		$lines = [];
		foreach ($effects->effects() as $effect) {
			if (
				$effect->getKind() !== 'read'
				|| $effect->getName() !== 'x'
				|| isset($lines[$effect->getPoint()->getLine()])
			) {
				continue;
			}

			$lines[$effect->getPoint()->getLine()] = true;
			$answers[] = self::render($effects->flow()->reachingWritesBefore($effect), $body->getStartLine());
		}

		return $answers;
	}

	private static function answer(ControlFlow $flow, Variable $variable, string $name, int $start): string
	{
		return self::render($flow->reachingWrites($variable, $name), $start);
	}

	private static function render(ReachingWrites $writes, int $start): string
	{
		$parts = [];
		$tiers = [];
		foreach ($writes->getWrites() as $write) {
			$effect = $write->getEffect();
			$parts[] = $effect === null
				? 'undefined'
				: $effect->getKind() . '@' . ($effect->getPoint()->getLine() - $start);
			$tiers[] = self::tierName($write->getTier());
		}

		return implode('|', $parts) . ' ' . ($tiers === [] ? 'none' : $tiers[0]);
	}

}
