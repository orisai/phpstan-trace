<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Summary;

use OriPhpstan\Trace\Summary\ScopeReach;
use PhpParser\ParserFactory;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;

final class ScopeReachTest extends BaseTestCase
{

	/**
	 * @dataProvider provideStatements
	 */
	public function testTheLocalsAStatementReachesWithoutNamingThem(
		string $code,
		bool $everyLocal,
		bool $includes
	): void
	{
		$stmts = (new ParserFactory())->createForHostVersion()->parse('<?php ' . $code);
		self::assertNotNull($stmts);
		self::assertCount(1, $stmts);

		$reach = ScopeReach::of($stmts[0]);

		self::assertSame($everyLocal, $reach->reachesEveryLocal());
		self::assertSame($includes, $reach->includesFile());
	}

	/**
	 * @return iterable<string, array{string, bool, bool}>
	 */
	public static function provideStatements(): iterable
	{
		yield 'locals by name' => ['$a = f($b);', false, false];
		yield 'variable variable' => ['$a = $$b;', true, false];
		yield 'extract()' => ['extract($a);', true, false];
		yield 'compact()' => ['$a = compact("b");', true, false];
		yield 'get_defined_vars()' => ['f(get_defined_vars());', true, false];
		yield 'parse_str()' => ['parse_str($a);', true, false];
		yield 'eval()' => ['eval($a);', true, false];
		yield 'include' => ['$a = include $b;', false, true];
		yield 'include and eval()' => ['f(require $b, eval($a));', true, true];
		yield 'inside a closure' => ['$a = function ($b) { extract($b); include $b; };', false, false];
	}

}
