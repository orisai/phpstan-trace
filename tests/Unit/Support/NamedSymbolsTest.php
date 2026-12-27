<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\NamedSymbols;
use PHPStan\Testing\PHPStanTestCase;
use function array_filter;
use function array_keys;

final class NamedSymbolsTest extends PHPStanTestCase
{

	/**
	 * @param list<string> $read the symbols whose declaration is read
	 * @param list<string> $named the others
	 *
	 * @dataProvider provideNames
	 */
	public function testNamesAreResolved(string $code, array $read, array $named = []): void
	{
		$symbols = NamedSymbols::in(self::getParser()->parseString("<?php namespace App; $code"));

		self::assertSame($read, array_keys(array_filter($symbols)));
		self::assertSame($named, array_keys(array_filter($symbols, static fn (bool $isRead): bool => !$isRead)));
	}

	/**
	 * @return iterable<string, array{0: string, 1: list<string>, 2?: list<string>}>
	 */
	public function provideNames(): iterable
	{
		yield 'a function, in the namespace first' => ['foo();', ['function foo', 'function app\foo']];
		yield 'a fully qualified function' => ['\Foo();', ['function foo']];
		yield 'an imported function' => ['use function X\foo; foo();', ['function x\foo']];
		yield 'a function called by a value' => ['$foo();', []];
		yield 'a constant, in the namespace first' => ['echo Foo;', ['constant Foo', 'constant app\Foo']];
		yield 'a literal' => ['echo true, NULL;', []];
		yield 'a class of a constant' => ['echo Foo::Bar;', ['class App\Foo']];
		yield 'the class itself' => ['class A { const B = self::C; }', []];
		yield 'a class of a value' => ['echo $foo::Bar;', []];
		yield 'the places of a class' => [
			'use X\{B, C}; class A extends B implements C { use D; function f(E $e): F { new G; H::i(); J::$k; } }',
			[],
			['class X\B', 'class X\C', 'class App\D', 'class App\E', 'class App\F', 'class App\G', 'class App\H', 'class App\J'],
		];

		yield 'an import nothing uses' => ['use X\Foo;', []];
		yield 'the types of PHPDoc tags' => [
			"use X\\Y as Z;\n/**\n * Text of Nothing.\n * @template T of Bound\n * @return array<int, Item>|null Nothing\n"
				. " * @phpstan-type Row array{a: Cell}\n * @phpstan-import-type Imported from Types\n * @mixin Z\\Mixed_\n"
				. " * @extends \\Generic<Z>\n */\nclass A {}",
			['class App\Types', 'class X\Y\Mixed_', 'class Generic', 'class X\Y'],
			['class App\Bound', 'class App\Item', 'class App\Cell'],
		];

		yield 'a tag without a type' => ["/** @param | \$a */\nfunction f() {}", []];
		yield 'no class can be named so' => ["/** @return class-string|array-key|self|void */\nfunction f() {}", []];
	}

	public function testABodyCountsAsADeclarationOnlyWhereItDeclares(): void
	{
		$ast = self::getParser()->parseString(
			'<?php function f(A $a = B::C): ?D { E::f(); } class G { function h() { I::j(); } }'
			. ' function k() { L::m(); class N extends O {} } P::q(); abstract class R { abstract function s(); }',
		);

		self::assertSame(
			['class A', 'class B', 'class D', 'class L', 'class O', 'class P'],
			array_keys(NamedSymbols::inDeclarations($ast)),
		);
	}

}
