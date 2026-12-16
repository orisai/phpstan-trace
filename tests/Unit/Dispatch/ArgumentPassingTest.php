<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Dispatch;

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
use const PHP_VERSION_ID;

final class ArgumentPassingTest extends PHPStanTestCase
{

	public function testACallTakesAnArgumentByReferenceAsItsCalleeDeclaresIt(): void
	{
		[$calls, $effects, $class] = $this->cases();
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
				$class,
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
			$passing->declared($calls[2], 1, $effects, $class, static fn () => null, static function (): void {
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
		[$calls, $effects, $class] = $this->cases();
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
				$class,
				static fn () => null,
				static function (): void {
				},
			);
		}

		self::assertSame([true, false, true, false], $answers);
	}

	public function testTheParameterTakingAnArgumentIsTheOneItsPositionOrNameNames(): void
	{
		[$calls, $effects, $class] = $this->cases();
		$reflectionProvider = self::createReflectionProvider();
		$passing = new ArgumentPassing($reflectionProvider);
		$known = $reflectionProvider->getClass(PassingCases::class);
		$receiverOf = static fn (Expr $receiver): ?ClassReflection => $receiver instanceof Variable
			&& $receiver->name === 'known'
				? $known
				: null;
		$read = static function (): void {
		};
		$describe = static fn (?array $parameter): ?string => $parameter === null
			? null
			: $parameter[0]->getName() . ' ' . $parameter[1];
		$answers = [];
		foreach ($calls as $call) {
			$answers[] = $describe($passing->parameter($call, 0, $effects, $class, $receiverOf, $read));
		}

		self::assertSame(
			[
				'byReference value',
				'byValue value',
				'variadic first',
				null,
				null,
				'mixed first',
				null,
				'instance value',
				null,
				null,
				'__construct value',
				null,
				null,
				null,
				null,
				null,
				null,
				null,
				PHP_VERSION_ID < 80_000 ? 'sort array_arg' : 'sort array',
				PHP_VERSION_ID < 80_000 ? 'count var' : 'count value',
				null,
				null,
				null,
			],
			$answers,
		);
		self::assertNull($passing->parameter($calls[2], 1, $effects, $class, $receiverOf, $read), 'a variadic one');

		$named = [];
		foreach ([[$calls[5], 'second'], [$calls[1], 'other']] as [$call, $name]) {
			$renamed = clone $call;
			assert($renamed instanceof StaticCall);
			$arg = $renamed->args[0];
			assert($arg instanceof Arg);
			$renamed->args = [new Arg($arg->value, false, false, [], new Identifier($name))];
			$named[] = $describe($passing->parameter($renamed, 0, $effects, $class, $receiverOf, $read));
		}

		self::assertSame(['mixed second', null], $named);
	}

	public function testTheCalleeIsTheDeclarationTheCallRuns(): void
	{
		[$calls, $effects, $class] = $this->cases();
		$reflectionProvider = self::createReflectionProvider();
		$passing = new ArgumentPassing($reflectionProvider);
		$known = $reflectionProvider->getClass(PassingCases::class);
		$receiverOf = static fn (Expr $receiver): ?ClassReflection => $receiver instanceof Variable
			&& $receiver->name === 'known'
				? $known
				: null;
		$read = static function (): void {
		};
		$answers = [];
		foreach ($calls as $call) {
			$callee = $passing->callee($call, $effects, $class, $receiverOf, $read);
			$answers[] = $callee === null || $callee === false ? $callee : $callee->getName();
		}

		self::assertSame(
			[
				'byReference',
				'byValue',
				'variadic',
				'mixed',
				'byValue',
				'mixed',
				'byValue',
				'instance',
				null,
				null,
				'__construct',
				false,
				null,
				null,
				null,
				null,
				null,
				null,
				'sort',
				'count',
				null,
				null,
				null,
			],
			$answers,
		);
	}

	public function testACalleeAFreeBodyDoesNotNameIsNotKnown(): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$passing = new ArgumentPassing($reflectionProvider);
		$call = new StaticCall(new Node\Name('self'), 'byValue', [new Arg(new Variable('v'))]);
		$node = new Function_('free', ['stmts' => [new Node\Stmt\Expression($call)]]);

		self::assertNull(
			$passing->declared(
				$call,
				0,
				VariableEffects::of($node),
				null,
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
				null,
				static fn () => null,
				static function (): void {
				},
			),
			'a call the body does not make',
		);
	}

	/**
	 * @return array{list<CallLike>, VariableEffects, ClassReflection}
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

		return [$calls, VariableEffects::of($node), $class];
	}

}
