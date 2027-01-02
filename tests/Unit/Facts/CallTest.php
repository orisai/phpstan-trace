<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\Call;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Function_;
use PHPUnit\Framework\TestCase;
use function array_map;
use function get_class;
use function implode;
use function is_string;
use function sprintf;
use function strrpos;
use function substr;

final class CallTest extends TestCase
{

	use ParsesBodies;

	public function testCallSitesAreListedInTheOrderTheyRunWithTheirNamesAndArguments(): void
	{
		self::assertSame(
			[
				'function g() [N\\g, g] ()',
				'function f() [N\\f, f] (call, &$b, ...$c, named: $d)',
				'method m() on Variable ($x)',
				'nullsafeMethod n() on Variable ()',
				'static s() class N\\C ()',
				'static s() class self ()',
				'new class N\\D ()',
				'new class - ()',
				'function computed on Variable ($e)',
				'function N\\Foo\\extract() [N\\Foo\\extract] ()',
				'function strlen() [strlen] ()',
				'method m() on Variable ()',
				'method first() on MethodCall (callable)',
				'function f() [N\\f, f] (callable)',
			],
			self::calls('<?php namespace N;
				f(g(), &$b, ...$c, named: $d);
				$o->m($x);
				$o?->n();
				C::s();
				self::s();
				new D();
				new class {};
				$e($e);
				Foo\extract();
				\strlen();
				$o->m()->first(...);
				f($d, ?);
			', true),
		);
	}

	public function testANameNotResolvedByTheParserIsTakenInTheNamespaceOfTheWalk(): void
	{
		self::assertSame(
			[
				'function f() [A\\f, f] ()',
				'function B\\f() [A\\B\\f] ()',
				'function g() [g] ()',
				'static s() class A\\C ()',
			],
			self::calls('<?php namespace A { f(); B\f(); \g(); C::s(); }'),
		);
	}

	public function testACallLookingLikeAScopeAccessIsLocatedWithoutAnEffect(): void
	{
		$body = self::bodyOf('<?php
			Foo\extract();
			call_user_func("compact");
			call_user_func("assert", 1);
			call_user_func_array("compact", []);
		', true);
		$effects = VariableEffects::of($body, 80_400);
		self::assertSame([], $effects->effects());
		self::assertSame(
			[
				'function Foo\\extract() [Foo\\extract] ()',
				'function call_user_func() [call_user_func] (literal)',
				'function call_user_func() [call_user_func] (literal, literal)',
				'function call_user_func_array() [call_user_func_array] (literal, literal)',
			],
			array_map(static fn (Call $call): string => self::describeCall($call), $effects->calls()),
		);
	}

	public function testACallIsAPositionOfTheFlow(): void
	{
		$body = self::bodyOf('<?php $a = 1; f($a); $a = 2; g();');
		$effects = VariableEffects::of($body);
		$flow = $effects->flow();
		[$f, $g] = $effects->calls();
		self::assertSame(2, $flow->reaches($f->getNode(), $g->getNode()));
		self::assertSame(2, $flow->ranBefore($f->getNode(), $g->getNode()));
		self::assertSame(2, $flow->changedBetween($f->getNode(), $g->getNode(), 'a'));
	}

	public function testTheCallSiteOfANodeOfTheBody(): void
	{
		$body = self::bodyOf('<?php f(); g();');
		$effects = VariableEffects::of($body);
		[$f, $g] = $effects->calls();
		self::assertSame($g, $effects->callOf($g->getNode()));
		self::assertSame($f, $effects->callOf($f->getNode()));
		self::assertNull($effects->callOf(clone $f->getNode()));
	}

	/**
	 * @return list<string>
	 */
	private static function calls(string $code, bool $resolveNames = false): array
	{
		$body = $resolveNames ? self::bodyOf($code, true) : new Function_('{main}', ['stmts' => self::parse($code)]);

		return array_map(
			static fn (Call $call): string => self::describeCall($call),
			VariableEffects::of($body)->calls(),
		);
	}

	private static function describeCall(Call $call): string
	{
		$callee = $call->getCallee();
		$class = get_class($callee);

		return sprintf(
			'%s %s%s (%s)',
			$call->getKind(),
			$call->getName() !== null ? $call->getName() . '()' : ($call->getKind() === Call::NEW ? 'class' : 'computed'),
			$call->getFunctionCandidates() !== []
				? ' [' . implode(', ', $call->getFunctionCandidates()) . ']'
				: ($call->getKind() === Call::STATIC || $call->getKind() === Call::NEW
					? ($call->getKind() === Call::NEW ? ' ' : ' class ') . ($call->getClassName() ?? '-')
					: ($callee instanceof Name ? '' : ' on ' . substr($class, (int) strrpos($class, '\\') + 1))),
			$call->isPartialFunctionApplication()
				? 'callable'
				: implode(', ', array_map(static fn (Arg $arg): string => self::argument($arg), $call->getArguments())),
		);
	}

	private static function argument(Arg $arg): string
	{
		$value = $arg->value;

		return ($arg->name !== null ? $arg->name->toString() . ': ' : '')
			. ($arg->byRef ? '&' : '')
			. ($arg->unpack ? '...' : '')
			. ($value instanceof Variable && is_string($value->name)
				? '$' . $value->name
				: ($value instanceof Expr\CallLike ? 'call' : 'literal'));
	}

}
