<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use LogicException;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PHPUnit\Framework\TestCase;
use WeakReference;
use function gc_disable;
use function gc_enable;
use function gc_enabled;

/**
 * PHPStan runs without the cycle collector, so a tree whose facts were computed is freed only when nothing it holds
 * leads back to it.
 */
final class VariableEffectsReleaseTest extends TestCase
{

	use ParsesBodies;

	private const CODE = '<?php
		$m = new Box();
		foreach ($items as $item) { $m->add($item); }
		$f = function () use ($m) { return $m; };
		echo $f();
		class Box {
			public function add($item): void { if ($item === null) { return; } $this->items[] = $item; }
		}
	';

	public function testAForgottenTreeIsFreedWithoutTheCycleCollector(): void
	{
		$enabled = gc_enabled();
		gc_disable();
		try {
			$stmts = self::parse(self::CODE);
			$method = (new NodeFinder())->findFirstInstanceOf($stmts, ClassMethod::class);
			self::assertNotNull($method);
			self::compute($stmts, $method);
			$tree = WeakReference::create($stmts[0]);
			$body = WeakReference::create($method);

			VariableEffects::forget($stmts);
			unset($stmts, $method);

			self::assertNull($tree->get(), 'the top level');
			self::assertNull($body->get(), 'the method');
		} finally {
			if ($enabled) {
				gc_enable();
			}
		}
	}

	public function testFactsHeldBeforeTheTreeWasForgottenStayWhole(): void
	{
		$stmts = self::parse(self::CODE);
		$effects = VariableEffects::ofStatements($stmts);
		$scope = $effects->scope();
		$computed = VariableEffects::computed();

		VariableEffects::forget($stmts);

		self::assertSame($scope, $effects->scope());
		self::assertSame($stmts, $effects->getNode()->getStmts());
		self::assertNotSame($effects, VariableEffects::ofStatements($stmts), 'computed again');
		self::assertSame($computed + 1, VariableEffects::computed());
	}

	public function testAScopeTierOutlivingItsFactsSaysSo(): void
	{
		$stmts = self::parse(self::CODE);
		$scope = VariableEffects::ofStatements($stmts)->scope();
		VariableEffects::forget($stmts);

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('The facts of this scope tier were freed');
		$scope->flow();
	}

	/**
	 * @param list<Stmt> $stmts
	 */
	private static function compute(array $stmts, ClassMethod $method): void
	{
		$main = VariableEffects::ofStatements($stmts);
		$main->flow();
		$main->structure();
		$main->objects();
		$main->scope()->flow();
		$main->scope()->objects();
		foreach ($main->closures() as $closure) {
			$closure->scope()->flow();
		}

		$own = VariableEffects::of($method);
		$own->scope()->ofContext('Box')->flow();
		$own->objects();
	}

}
