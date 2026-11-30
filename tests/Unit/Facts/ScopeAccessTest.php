<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\VariableEffects;
use PHPUnit\Framework\TestCase;

final class ScopeAccessTest extends TestCase
{

	use ParsesBodies;

	public function testAssertOfCodeReachesTheScopeBelowPhp8Only(): void
	{
		$code = '<?php function f() { assert(\'$x = 1\'); assert("$y > 0"); assert($z > 0); }';
		$expected = static fn (string $tier): array => [
			'read * ' . $tier . ' assert',
			'mayWrite * ' . $tier . ' assert',
			'read $y certain value',
			'read * ' . $tier . ' assert',
			'mayWrite * ' . $tier . ' assert',
			'read $z certain value',
		];
		self::assertSame($expected('possible'), self::effectsOf($code, null));
		self::assertSame($expected('possible'), self::effectsOf($code, 70_400));
		self::assertSame($expected('never'), self::effectsOf($code, 80_000));
	}

	public function testACallUserFuncOfALiteralScopeFunctionIsADirectCallWhenCompiledSo(): void
	{
		self::assertSame(
			[
				'read $row possible byReference:function',
				'mayWrite $row possible byReference:function',
				'mayWrite * possible callUserFunc:extract',
				'read $a certain callUserFunc:compact',
				'read $b certain callUserFunc:compact',
				'read * certain callUserFunc:get_defined_vars',
				'read $args possible byReference:function',
				'mayWrite $args possible byReference:function',
				'mayWrite * possible callUserFunc:extract',
				'read $row certain callUserFunc:func_get_args',
				'read $args certain callUserFunc:func_get_args',
				'read $p certain callUserFunc:func_get_args',
			],
			self::effectsOf('<?php function f($row, $args, $p) {
				call_user_func("extract", $row);
				call_user_func_array("compact", ["a", ["b"]]);
				\call_user_func("get_defined_vars");
				call_user_func_array("extract", $args);
				call_user_func("func_get_args");
			}', 80_400, true),
		);
	}

	public function testACallUserFuncResolvedAtRunTimeIsADynamicCallPhpForbidsSince71(): void
	{
		$code = '<?php namespace N; function f($r) { call_user_func("extract", $r); \call_user_func("\\\\extract", $r); }';
		$expected = static fn (string $tier): array => [
			'read $r possible byReference:function',
			'mayWrite $r possible byReference:function',
			'mayWrite * ' . $tier . ' callUserFunc:extract',
			'read $r possible byReference:function',
			'mayWrite $r possible byReference:function',
			'mayWrite * ' . $tier . ' callUserFunc:extract',
		];
		self::assertSame($expected('never'), self::effectsOf($code, 70_100, true));
		self::assertSame($expected('possible'), self::effectsOf($code, 70_000, true));
		self::assertSame($expected('possible'), self::effectsOf($code, null, true));
	}

	public function testAnUnresolvedCallUserFuncInANamespaceOfTheWalkIsDynamic(): void
	{
		$body = self::mainOf('<?php namespace N; call_user_func("extract", $r);');
		$described = [];
		foreach (VariableEffects::of($body, 80_400)->effects() as $effect) {
			$described[] = self::describe($effect);
		}

		self::assertSame(
			[
				'read $r possible byReference:function',
				'mayWrite $r possible byReference:function',
				'mayWrite * never callUserFunc:extract',
			],
			$described,
		);
	}

	public function testFunctionArgumentsReadTheParameters(): void
	{
		self::assertSame(
			[
				'read $a certain funcGetArgs:func_get_args',
				'read $b certain funcGetArgs:func_get_args',
				'read $i certain funcGetArgs:func_get_args',
				'read $rest certain funcGetArgs:func_get_args',
				'read $b certain funcGetArgs:func_get_arg',
				'read $rest certain funcGetArgs:func_get_arg',
				'read $i possible byReference:function',
				'mayWrite $i possible byReference:function',
				'read $a possible funcGetArgs:func_get_arg',
				'read $b possible funcGetArgs:func_get_arg',
				'read $i possible funcGetArgs:func_get_arg',
				'read $rest possible funcGetArgs:func_get_arg',
			],
			self::effectsOf('<?php function f($a, $b, $i, ...$rest) {
				func_get_args();
				func_get_arg(1);
				func_get_arg(7);
				func_get_arg($i);
			}', null),
		);
	}

	public function testCompactOfLiteralNamesReadsExactlyThose(): void
	{
		self::assertSame(
			[
				'read * never scopeByName:compact',
				'read $a certain scopeByName:compact',
				'read $b certain scopeByName:compact',
				'read $c certain scopeByName:compact',
				'read $n possible byReference:function',
				'mayWrite $n possible byReference:function',
				'read * possible scopeByName:compact',
				'read $d certain scopeByName:compact',
			],
			self::effectsOf('<?php function f($n) { compact("a", ["b", ["c"]]); compact($n, "d"); }', null, true),
		);
	}

	public function testParseStrWithoutAResultWritesTheScopeBelowPhp8(): void
	{
		self::assertSame(
			['read $s possible byReference:function', 'mayWrite $s possible byReference:function', 'mayWrite * never scopeByName:parse_str'],
			self::effectsOf('<?php function f($s) { parse_str($s); }', 80_000, true),
		);
	}

	/**
	 * @return list<string>
	 */
	private static function effectsOf(string $code, ?int $phpVersionId, bool $resolveNames = false): array
	{
		$described = [];
		foreach (VariableEffects::of(self::bodyOf($code, $resolveNames), $phpVersionId)->effects() as $effect) {
			if (!$effect->getPoint()->isEntry()) {
				$described[] = self::describe($effect);
			}
		}

		return $described;
	}

}
