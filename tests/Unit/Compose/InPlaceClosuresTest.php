<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Compose;

use OriPhpstan\Trace\Compose\Composer;
use OriPhpstan\Trace\Compose\Frame;
use OriPhpstan\Trace\Compose\PathObserver;
use OriPhpstan\Trace\Compose\PathState;
use OriPhpstan\Trace\Dispatch\CallResolver;
use OriPhpstan\Trace\Summary\MethodSummaries;
use OriPhpstan\Trace\VendorBoundary;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Observed\InPlaceClosures;
use Tests\OriPhpstan\Trace\Unit\MarkState;
use Tests\OriPhpstan\Trace\Unit\TracedValueHooks;
use function array_values;
use function assert;
use function realpath;
use function sort;
use function strlen;
use function strncmp;

/** An observer tells a closure running where it is created from one kept for later. */
final class InPlaceClosuresTest extends PHPStanTestCase
{

	/**
	 * @param list<string> $expected
	 *
	 * @dataProvider provideRuns
	 */
	public function testWhereAClosureRuns(string $method, array $expected): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$root = realpath(__DIR__ . '/../Fixtures');
		self::assertNotFalse($root);

		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);
		$composer = new Composer(
			$reflectionProvider,
			new MethodSummaries($parser),
			new CallResolver(),
			new VendorBoundary(static fn (string $file): bool => strncmp($file, $root, strlen($root)) === 0),
			new TracedValueHooks(),
			$reflectionProvider->getClass(InPlaceClosures::class),
		);
		$observer = new class implements PathObserver {

			/** @var array<string, string> */
			public array $runs = [];

			public function reached($node, Frame $frame, PathState $state): void
			{
				$mark = $node instanceof StaticCall
					&& $node->name instanceof Identifier
					&& $node->name->toString() === 'mark'
						? $node->getArgs()[0]->value
						: null;
				if (!$mark instanceof String_) {
					return;
				}

				$run = $mark->value . ' ' . ($frame->isInPlace() ? 'in place' : 'later')
					. ($frame->getHandedTo() === null ? ' invoked' : ' handed')
					. ($frame->getCreation() !== null && $frame->getCreation()->isInPlace() ? ' nested' : '');
				$this->runs[$run] = $run;
			}

			public function left(Frame $frame, PathState $state, bool $returning): void
			{
				// Only the calls reached are read.
			}

		};
		$composer->observe($observer);
		$composer->invokeNamed($method, [new PathState([], new MarkState([]))]);

		$runs = array_values($observer->runs);
		sort($runs);
		self::assertSame($expected, $runs);
	}

	/**
	 * @return iterable<string, array{string, list<string>}>
	 */
	public static function provideRuns(): iterable
	{
		yield 'an internal function' => ['toAFunction', ['ran in place handed']];
		yield 'a named argument' => ['named', ['ran in place handed']];
		yield 'a later-invoked parameter' => ['toALaterFunction', ['ran later handed']];
		yield 'an annotated method' => ['toAnAnnotatedMethod', ['ran in place handed', 'ran in place invoked']];
		yield 'an annotated static method' => [
			'toAnAnnotatedStaticMethod',
			['ran in place handed', 'ran in place invoked'],
		];

		yield 'an annotated constructor' => ['toAnAnnotatedConstructor', ['ran in place handed', 'ran in place invoked']];
		yield 'a method' => ['toAMethod', ['ran later handed', 'ran later invoked']];
		yield 'a variadic parameter' => ['variadic', ['first in place handed', 'second in place handed']];
		yield 'an annotated function keeping it' => ['toALaterFirstPartyFunction', ['ran later handed']];
		yield 'an invoked expression' => ['invokedExpression', ['ran in place invoked']];
		yield 'a called local' => ['calledLocal', ['ran in place invoked']];
		yield 'a local handed to a function' => ['localToAFunction', ['ran in place handed']];
		yield 'a first-class callable of a local' => [
			'firstClassCallableOfALocal',
			['ran in place handed', 'ran in place invoked'],
		];

		yield 'call_user_func()' => ['userFunction', ['ran in place handed', 'ran in place invoked']];
		yield 'nested' => ['nested', ['ran in place invoked nested']];
		yield 'called in a nested closure' => ['calledInANestedClosure', ['ran in place invoked']];
		yield 'called in a kept closure' => ['calledInAKeptClosure', ['ran later invoked']];
		yield 'returned' => ['returned', ['ran later invoked']];
	}

}
