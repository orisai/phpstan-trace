<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\Selection;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\TestCase;

/** The selections answer what PHP does: a write they cannot rule out makes the answer open. */
final class SelectionTest extends TestCase
{

	public function testTheCallableCompositionsAssignedOnce(): void
	{
		self::assertTrue(self::callable('$f = function () {}; $f();'));
		self::assertTrue(self::callable('$f = fn () => 1; $f--;'), 'a decrement is no write');
		self::assertFalse(self::callable('$f = fn () => 1; $f++;'));
		self::assertFalse(self::callable('$f = fn () => 1; try {} catch (E $f) {}'));
		self::assertFalse(self::callable('$f = fn () => 1; m($f);'), 'any argument');
		self::assertFalse(self::callable('$f = fn () => 1; $x = &$f;'));
		self::assertFalse(self::callable('$f = fn () => 1; $x = [&$f];'));
		self::assertFalse(self::callable('$f = fn () => 1; include "x.php";'));
		self::assertFalse(
			self::callable('$f = fn () => 1; $g = function () { $f = 1; };'),
			'a closure writes the outer',
		);
		self::assertFalse(self::callable('$f = fn () => 1; $g = function () { $$n = 1; };'));
		self::assertTrue(self::callable('$f = fn () => 1; global $g; static $s;'));
		self::assertTrue(self::callable('$f = fn () => 1; $g = function () use ($f) {};'));
		self::assertFalse(self::callable('$f = fn () => 1; $g = function () use (&$f) {};'));
		self::assertFalse(self::callable('$f = new A();'));
		self::assertFalse(self::callable('$f = fn () => 1; extract(...);'), 'a first-class callable of extract()');
		self::assertTrue(self::callable('', '$f'), 'a parameter written no way');
		self::assertFalse(self::callable('', '&$f'));
	}

	public function testTheDeclaredClassesAssignedOnce(): void
	{
		self::assertSame('new A()', self::declared('$f = new A(); $f->run();'));
		self::assertFalse(self::declared('$f = new A(); try {} catch (E $f) {}'), 'a catch rebinds');
		self::assertSame('new A()', self::declared('$f = new A(); $f++; $f--;'), 'an object is no number');
		self::assertFalse(self::declared('$f = new A(); m($f);'), 'a function argument may be by reference');
		self::assertFalse(self::declared('$f = new A(); $o->m($f);'), 'a method argument may be by reference');
		self::assertFalse(self::declared('$f = new A(); X::m($f);'));
		self::assertFalse(self::declared('$f = new A(); new X($f);'));
		self::assertFalse(self::declared('$f = new A(); $x = &$f;'), 'the source of =& is written through');
		self::assertFalse(self::declared('$f = new A(); $y = [&$f];'));
		self::assertFalse(self::declared('$f = new A(); include "x.php";'), 'an include may rewrite any local');
		self::assertFalse(self::declared('$f = new A(); eval("");'));
		self::assertSame('new A()', self::declared('$f = new A(); $g = function () { $f = 1; $$n = 1; };'));
		self::assertSame('new A()', self::declared('$f = new A(); $f->p = 1; $a[$f] = 1; $c = clone $f;'));
		self::assertSame(
			'new A()',
			self::declared('$f = new A(); extract(...); compact("f"); get_defined_vars(); parse_str($s, $o);'),
			'no scope write',
		);
		self::assertFalse(self::declared('$f = new A(); static $other;'), 'any static');
		self::assertFalse(self::declared('$f = new A(); global $other;'), 'any global');
		self::assertFalse(self::declared('$f = new A(); $$n = 1;'));
		self::assertFalse(self::declared('$f = new A(); extract($a);'));
		self::assertFalse(self::declared('$f = new A(); $f .= "";'));
		self::assertFalse(self::declared('$f = new A(); $f = &$g;'));
		self::assertFalse(self::declared('$f = new A(); [$f] = [];'));
		self::assertFalse(self::declared('$f = new A(); unset($f);'));
		self::assertFalse(self::declared('$f = new A(); $f = new B();'));
		self::assertFalse(self::declared('$f = new A(); $g = function () use (&$f) {};'));
		self::assertFalse(self::declared('$f = new A();', '$f'));
		self::assertNull(self::declared('$f->run();', '$f'));
	}

	public function testTheForeachUnrollingsWrites(): void
	{
		self::assertFalse(self::writes('echo $v; $x = 1;'));
		self::assertTrue(self::writes('try {} catch (E $v) {}'), 'a catch rebinds');
		self::assertTrue(self::writes('$v++;'));
		self::assertTrue(self::writes('$v--;'));
		self::assertTrue(self::writes('f($v);'), 'a function argument may be by reference');
		self::assertTrue(self::writes('$o->m($v);'), 'a method argument may be by reference');
		self::assertTrue(self::writes('X::m($v);'));
		self::assertTrue(self::writes('new X($v);'));
		self::assertTrue(self::writes('$x = &$v;'), 'the source of =& is written through');
		self::assertTrue(self::writes('$x = [&$v];'));
		self::assertTrue(self::writes('include "x.php";'), 'an include may rewrite any local');
		self::assertTrue(self::writes('eval("");'));
		self::assertTrue(self::writes('extract($a);'));
		self::assertFalse(self::writes('extract(?); parse_str($s, ?);'), 'a partial application runs nothing');
		self::assertFalse(self::writes('extract(...); compact("v"); get_defined_vars();'), 'no scope write');
		self::assertTrue(self::writes('$g = function () use (&$v) { $v = 1; };'), 'a closure holding a reference');
		self::assertTrue(self::writes('$g();', '$g = function () use (&$v) { $v = 1; };'), 'a reference bound before');
		self::assertTrue(self::writes('$x = 2;', '$x = &$v;'));
		self::assertFalse(self::writes('$g = fn () => function () use (&$v) { $v = 1; };'), 'a reference to a copy');
		self::assertFalse(self::writes('$g = function () { $v = 1; };'), 'the closure\'s own local');
		self::assertTrue(self::writes('$a[$v] = 1;'), 'a read in a written place');
		self::assertTrue(self::writes('$v->p = 1;'));
		self::assertTrue(self::writes('unset($other);'), 'any unset');
		self::assertTrue(self::writes('static $s;'), 'any static');
		self::assertTrue(self::writes('$$n = 1;'));
		self::assertTrue(self::writes('$a[function () { return $v; }] = 1;'), 'a closure in a written place');
	}

	private static function callable(string $code, string $parameter = ''): bool
	{
		return Selection::assignedOnceAsCallableComposition(
			VariableEffects::of(self::function($code, $parameter)),
			'f',
		);
	}

	/**
	 * @return string|false|null
	 */
	private static function declared(string $code, string $parameter = '')
	{
		$assigned = Selection::assignedOnceAsDeclaredClasses(
			VariableEffects::of(self::function($code, $parameter)),
			'f',
		);

		return $assigned instanceof Expr ? (new Standard())->prettyPrintExpr($assigned) : $assigned;
	}

	private static function writes(string $body, string $before = ''): bool
	{
		$function = self::function($before . ' foreach ([1, 2] as $v) { ' . $body . ' }');
		$foreach = (new NodeFinder())->findFirstInstanceOf($function->stmts, Foreach_::class);
		self::assertNotNull($foreach);

		return Selection::writesAnyAsForeachUnrolling(VariableEffects::of($function), $foreach->stmts, ['v']);
	}

	private static function function(string $code, string $parameter = ''): Function_
	{
		$stmts = (new ParserFactory())->createForNewestSupportedVersion()->parse(
			'<?php function t(' . $parameter . ') { ' . $code . ' }',
		);
		$function = $stmts[0] ?? null;
		self::assertInstanceOf(Function_::class, $function);

		return $function;
	}

}
