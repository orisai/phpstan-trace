<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\Declaration;
use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPUnit\Framework\TestCase;
use function array_map;
use function array_slice;
use function sprintf;
use function str_repeat;

final class DeclarationAndAnnotationTest extends TestCase
{

	use ParsesBodies;

	public function testADocTagNamingAVariableAnnotatesItAtTheStatement(): void
	{
		$effects = VariableEffects::of(self::mainOf('<?php
			/** @var Foo $a */
			$a = make();
			/**
			 * @phpstan-var array<int, string> $b
			 * @psalm-var list<string> $c @var $d Bar
			 */
			echo $b;
			/* @var Baz $e not a doc comment */
			$e = 1;
			function f() { /** @var int $inner */ $inner = 1; }
		'));
		self::assertSame(
			[
				'annotated $a certain varTag:var Foo @1',
				'annotated $b certain varTag:phpstan-var array<int, string> @3',
				'annotated $c certain varTag:psalm-var list<string> @3',
				'annotated $d certain varTag:var Bar @3',
			],
			array_map(
				static fn (VariableEffect $effect): string => sprintf(
					'%s %s @%d',
					self::describe($effect),
					$effect->getAnnotatedType(),
					$effect->getPoint()->getId(),
				),
				$effects->annotations(),
			),
		);
		self::assertSame(
			[],
			array_map(static fn (VariableEffect $effect): string => self::describe($effect), $effects->globals()),
		);
	}

	public function testOfSeveralTagsOfAVariableTheOnePhpstanTakesAnnotatesIt(): void
	{
		$effects = VariableEffects::of(self::mainOf('<?php
			/**
			 * @phpstan-var list<int> $a
			 * @psalm-var list<string> $a
			 * @phan-var Foo $b
			 * @var array $a
			 * @var Bar $b
			 * @var int $c
			 * @var string $c
			 */
			echo $a;
			/** @var Baz $a */
			echo $a;
		'));
		self::assertSame(
			['$a phpstan-var list<int>', '$b phan-var Foo', '$c var string', '$a var Baz'],
			array_map(
				static fn (VariableEffect $effect): string => sprintf(
					'$%s %s %s',
					$effect->getName(),
					$effect->getReason()->getDetail(),
					$effect->getAnnotatedType(),
				),
				$effects->annotations(),
			),
		);
	}

	public function testDeclarationsAreListedWithoutComputingTheirBodies(): void
	{
		$count = 40;
		$code = '<?php
			function named($a) { $inner = function () {}; }
			class C { public function m($b) {} public static function s() {} }
			$anonymous = new class { public function a() {} };
			$arrow = fn ($x) => $x;
			if ($c) { function conditional() {} }
		' . str_repeat('$f = function ($p) { return $p; };', $count);
		$body = self::mainOf($code);
		$before = VariableEffects::computed();
		$effects = VariableEffects::of($body);
		$declarations = $effects->declarations();
		self::assertSame(
			$before + 2,
			VariableEffects::computed(),
			'the body and its arrow function, whose captures it needs',
		);
		self::assertCount(6 + $count, $declarations);
		self::assertSame(
			[
				'function named',
				'method C::m',
				'method C::s',
				'method {anonymous}::a',
				'arrowFunction',
				'function conditional',
				'closure',
			],
			array_map(
				static fn (Declaration $declaration): string => self::declared($declaration),
				[...array_slice($declarations, 0, 7)],
			),
		);
		self::assertSame($before + 2, VariableEffects::computed(), 'listing computes nothing');

		$method = $declarations[1]->effects();
		self::assertSame($before + 3, VariableEffects::computed());
		self::assertSame($method, $declarations[1]->effects());
		self::assertSame(
			['write $b certain parameter'],
			array_map(static fn (VariableEffect $effect): string => self::describe($effect), $method->effects()),
		);
		self::assertCount(1, $declarations[0]->effects()->declarations(), 'a nested closure belongs to its own body');
	}

	private static function declared(Declaration $declaration): string
	{
		$node = $declaration->getNode();
		if ($node instanceof ClassMethod) {
			$class = $declaration->getClass();

			return $declaration->getKind() . ' '
				. ($class !== null && $class->name !== null ? $class->name->toString() : '{anonymous}')
				. '::' . $node->name->toString();
		}

		return $declaration->getKind() . ($node instanceof Function_ ? ' ' . $node->name->toString() : '');
	}

}
