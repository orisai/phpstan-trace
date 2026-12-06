<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\Assumptions;
use OriPhpstan\Trace\Facts\CallEffect;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Stmt\Echo_;
use PhpParser\NodeFinder;
use PHPUnit\Framework\TestCase;
use function sprintf;

final class ThrowPositionsTest extends TestCase
{

	use ParsesBodies;

	/**
	 * @return iterable<string, array{string, bool}>
	 */
	public static function provideStatements(): iterable
	{
		yield 'a literal' => ['$a = 1;', false];
		yield 'a negative literal' => ['$a = -1.5;', false];
		yield 'a string' => ['$a = \'s\';', false];
		yield 'null' => ['$a = NULL;', false];
		yield 'a class name' => ['$a = Foo::class;', false];
		yield 'a variable copy' => ['$a = $b;', true];
		yield 'an array of plain values' => ['$a = [1, \'k\' => \'v\', [true]];', false];
		yield 'an array holding a variable' => ['$a = [1, $b];', true];
		yield 'a reference' => ['$a = &$b;', false];
		yield 'a coalescing assignment' => ['$a ??= \'s\';', false];
		yield 'unset' => ['unset($a, $b);', false];
		yield 'global' => ['global $a;', false];
		yield 'static' => ['static $a = 1, $b;', false];
		yield 'an empty statement' => [';', false];
		yield '$this' => ['$a = $this;', true];
		yield 'a constant' => ['$a = FOO;', true];
		yield 'a class constant' => ['$a = Foo::BAR;', true];
		yield 'static::class' => ['$a = static::class;', true];
		yield 'an interpolated string' => ['$a = "x$b";', true];
		yield 'a concatenating assignment' => ['$a .= \'s\';', true];
		yield 'an offset write' => ['$a[] = 1;', true];
		yield 'a property write' => ['$a->b = 1;', true];
		yield 'an unpacked array' => ['$a = [...$b];', true];
		yield 'a variable key' => ['$a = [$b => 1];', true];
		yield 'an operation' => ['$a = $b + 1;', true];
		yield 'a call' => ['$a = f();', true];
		yield 'a new' => ['$a = new Foo();', true];
		yield 'a static default of a new' => ['static $a = new Foo();', true];
		yield 'unset of an offset' => ['unset($a[1]);', true];
		yield 'a print' => ['print $a;', true];
		yield 'a variable variable' => ['$$a = 1;', true];
	}

	/**
	 * @dataProvider provideStatements
	 */
	public function testAStatementNoOperandMakesThrowIsNoPlaceAnExceptionLeavesFrom(
		string $statement,
		bool $throws
	): void
	{
		$body = self::bodyOf(sprintf('<?php function f($b) {
			$x = 1;
			try {
				$x = 2;
				%s
				$x = 3;
			} catch (Throwable $e) {
				echo $x;
			}
		}', $statement));
		$facts = VariableEffects::of($body);
		$echo = (new NodeFinder())->findFirstInstanceOf([$body], Echo_::class);
		self::assertNotNull($echo);

		self::assertSame($throws ? Tier::POSSIBLE : Tier::NEVER, $facts->flow()->runs($echo));
	}

	public function testOnlyTheOperationThrowsWhereTheStatementsBeforeItCannot(): void
	{
		$body = self::bodyOf('<?php function f() {
			try {
				$a = \'x\';
				$b = \'y\';
				require \'throws.php\';
			} catch (LogicException $e) {
				echo $a;
			}
		}');
		$facts = VariableEffects::of($body);
		$include = (new NodeFinder())->findFirstInstanceOf([$body], Include_::class);
		$echo = (new NodeFinder())->findFirstInstanceOf([$body], Echo_::class);
		self::assertNotNull($include);
		self::assertNotNull($echo);
		$throwing = Assumptions::none()
			->withCall($include, CallEffect::unknown()->throwing(['RuntimeException']))
			->withCatches(new ClassHierarchyCatches());

		self::assertSame(Tier::NEVER, $facts->flow($throwing)->runs($echo), 'a RuntimeException is no LogicException');
		self::assertSame(Tier::POSSIBLE, $facts->flow()->runs($echo));
	}

}
