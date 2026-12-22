<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Summary;

use OriPhpstan\Trace\Summary\KeptItems;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;

final class KeptItemsTest extends BaseTestCase
{

	/**
	 * @dataProvider provideBodies
	 */
	public function testWhetherTheTraceKeepsTheItemsOfAnAssignedArrayLiteral(string $body, bool $kept): void
	{
		$stmts = (new ParserFactory())->createForHostVersion()->parse('<?php function f($p) { ' . $body . ' }');
		self::assertNotNull($stmts);
		$function = $stmts[0];
		self::assertInstanceOf(Function_::class, $function);
		$assign = (new NodeFinder())->findFirstInstanceOf($function->stmts, Assign::class);
		self::assertInstanceOf(Assign::class, $assign);

		self::assertSame($kept, KeptItems::ofAssignment($assign, $function));
	}

	/**
	 * @return iterable<string, array{string, bool}>
	 */
	public static function provideBodies(): iterable
	{
		yield 'read by a literal key' => ['$x = ["a" => $p]; $y = $x["a"];', true];
		yield 'destructured from a local' => ['$x = ["a" => $p]; ["a" => $a] = $x;', true];
		yield 'returned' => ['$x = ["a" => $p]; return $x;', true];
		yield 'destructured where written' => ['["a" => $a] = ["a" => $p];', true];
		yield 'destructured by position' => ['[, $a, 3 => $b] = [$p, 1, 3 => 2];', true];
		yield 'destructured by an integer string key' => ['["1" => $a] = [1, $p];', true];
		yield 'handed to a call' => ['$x = ["a" => $p]; g($x);', false];
		yield 'read by an unknown key' => ['$x = ["a" => $p]; $y = $x[$p];', false];
		yield 'written to a parameter' => ['$p = ["a" => 1];', false];
		yield 'in a body reaching its scope by name' => ['$x = ["a" => $p]; extract($x);', false];
		yield 'under an unknown key' => ['$x = [$p => 1]; $y = $x["a"];', false];
		yield 'stored in a property' => ['$p->x = ["a" => $p];', false];
		yield 'to a variable variable' => ['$$p = ["a" => $p];', false];
		yield 'destructured into a property' => ['["a" => $p->x] = ["a" => $p];', false];
		yield 'destructured by reference' => ['[&$a] = [$p];', false];
		yield 'destructured by an unknown key' => ['[$p => $a] = [$p];', false];
		yield 'of a nested array' => ['[$a] = [[$p]];', false];
		yield 'no array literal' => ['$x = g();', false];
	}

}
