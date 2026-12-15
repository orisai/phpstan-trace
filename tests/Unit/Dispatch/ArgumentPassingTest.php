<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Dispatch;

use OriPhpstan\Trace\Compose\Frame;
use OriPhpstan\Trace\Dispatch\ArgumentPassing;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Summary\MethodSummaries;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PHPStan\Parser\Parser;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Passing\PassingCases;
use function array_keys;
use function array_map;
use function assert;
use function realpath;
use function sort;

final class ArgumentPassingTest extends PHPStanTestCase
{

	public function testACallTakesAnArgumentByReferenceAsItsCalleeDeclaresIt(): void
	{
		[$calls, $effects, $frame] = $this->cases();
		$reflectionProvider = self::createReflectionProvider();
		$passing = new ArgumentPassing($reflectionProvider);
		$known = $reflectionProvider->getClass(PassingCases::class);
		$read = [];
		$answers = [];
		foreach ($calls as $call) {
			$answers[] = $passing->declared(
				$call,
				0,
				$effects,
				$frame,
				static fn (Expr $receiver): ?ClassReflection => $receiver instanceof Variable
					&& $receiver->name === 'known'
						? $known
						: null,
				static function (string $file) use (&$read): void {
					$read[$file] = true;
				},
			);
		}

		self::assertSame(
			[
				true,
				false,
				false,
				true,
				false,
				false,
				null,
				true,
				null,
				null,
				true,
				false,
				null,
				null,
				null,
				null,
				null,
				null,
				true,
				false,
				null,
				null,
				null,
			],
			$answers,
		);
		self::assertTrue(
			$passing->declared($calls[2], 1, $effects, $frame, static fn () => null, static function (): void {
			}),
		);

		$files = array_map(static fn (string $file): string => (string) realpath($file), array_keys($read));
		sort($files);
		self::assertSame(
			[
				realpath(__DIR__ . '/../Fixtures/Passing/PassingCases.php'),
				realpath(__DIR__ . '/../Fixtures/Passing/PassingPlain.php'),
			],
			$files,
		);
	}

	public function testANamedArgumentTakesItsParameterOrTheVariadicOne(): void
	{
		[$calls, $effects, $frame] = $this->cases();
		$passing = new ArgumentPassing(self::createReflectionProvider());
		$answers = [];
		foreach ([[$calls[5], 'second'], [$calls[5], 'first'], [$calls[2], 'values'], [$calls[1], 'other']] as [$call, $name]) {
			$named = clone $call;
			assert($named instanceof StaticCall);
			$arg = $named->args[0];
			assert($arg instanceof Arg);
			$named->args = [new Arg($arg->value, false, false, [], new Identifier($name))];
			$answers[] = $passing->declared(
				$named,
				0,
				$effects,
				$frame,
				static fn () => null,
				static function (): void {
				},
			);
		}

		self::assertSame([true, false, true, false], $answers);
	}

	public function testACalleeTheFrameDoesNotNameIsNotKnown(): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$passing = new ArgumentPassing($reflectionProvider);
		$class = $reflectionProvider->getClass(PassingCases::class);
		$call = new StaticCall(new Node\Name('self'), 'byValue', [new Arg(new Variable('v'))]);
		$node = new Function_('free', ['stmts' => [new Node\Stmt\Expression($call)]]);
		$frame = new Frame($class, $class, 'free', __FILE__, 'free', $node, null, null, 'free()');

		self::assertNull(
			$passing->declared(
				$call,
				0,
				VariableEffects::of($node),
				$frame,
				static fn () => null,
				static function (): void {
				},
			),
		);
		self::assertNull(
			$passing->declared(
				new FuncCall(new Node\Name('sort'), [new Arg(new Variable('v'))]),
				0,
				VariableEffects::of($node),
				$frame,
				static fn () => null,
				static function (): void {
				},
			),
			'a call the body does not make',
		);
	}

	/**
	 * @return array{list<CallLike>, VariableEffects, Frame}
	 */
	private function cases(): array
	{
		$reflectionProvider = self::createReflectionProvider();
		$class = $reflectionProvider->getClass(PassingCases::class);
		$file = realpath(__DIR__ . '/../Fixtures/Passing/PassingCases.php');
		self::assertNotFalse($file);
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);
		$node = (new MethodSummaries($parser))->methodNode(
			$file,
			(int) $class->getNativeReflection()->getMethod('calls')->getStartLine(),
			'calls',
			PassingCases::class,
		);
		self::assertNotNull($node);
		$calls = [];
		foreach ((new NodeFinder())->find(
			$node->stmts ?? [],
			static fn (Node $inner): bool => $inner instanceof CallLike,
		) as $call) {
			assert($call instanceof CallLike);
			$calls[] = $call;
		}

		return [$calls, VariableEffects::of($node), new Frame($class, $class, 'calls', $file, 'calls', $node)];
	}

}
