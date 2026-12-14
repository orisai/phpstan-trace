<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\Declaration;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\TestCase;
use function array_map;
use function implode;

/**
 * PHP 8.5 allows closures in constant expressions: parameter defaults, attribute arguments, property defaults, class
 * constants and enum cases. PHP-Parser 5 parses them on every profile; each is listed as a declaration of the body
 * holding it, never walked as that body's code.
 */
final class ConstantExpressionClosureTest extends TestCase
{

	use ParsesBodies;

	private const CODE = '<?php
		#[Attr(static function () { return 1; })]
		class C
		{
			public $h = static function () { return 2; };

			public const K = static fn () => 3;

			#[Attr(static fn () => 4)]
			public function m($f = static function ($x) { return static fn () => $x; }, #[Attr(static fn () => 5)] $g = 1)
			{
				$a = function () {};
			}
		}

		enum E: string
		{
			#[Attr(static fn () => 6)]
			case A = "a";
		}

		#[Attr(static fn () => 7)]
		function f() {}

		const G = static fn () => 8;

		$h = #[Attr(static fn () => 9)] static fn () => 10;
	';

	public function testEachIsADeclarationOfTheBodyHoldingIt(): void
	{
		$stmts = self::parse(self::CODE);
		$main = VariableEffects::of(new Function_('{main}', ['stmts' => $stmts]));

		self::assertSame(
			'closure attribute C 1, closure property C 2, arrowFunction classConstant C 3, arrowFunction attribute C 4,'
			. ' method - C -, arrowFunction attribute E 6, arrowFunction attribute - 7, function - - -,'
			. ' arrowFunction - - 8, arrowFunction attribute - 9, arrowFunction - - 10',
			self::described($main->declarations()),
		);

		$method = (new NodeFinder())->findFirstInstanceOf($stmts, ClassMethod::class);
		self::assertNotNull($method);
		self::assertSame(
			'closure parameter - x, arrowFunction attribute - 5, closure - - -',
			self::described(VariableEffects::of($method)->declarations()),
			'a parameter\'s default and attribute are the method\'s, the nested arrow function the closure\'s own',
		);
		$default = VariableEffects::of($method)->declarations()[0]->effects();
		self::assertSame('arrowFunction - - $x', self::described($default->declarations()));
	}

	/**
	 * @param list<Declaration> $declarations
	 */
	private static function described(array $declarations): string
	{
		return implode(', ', array_map(static function (Declaration $declaration): string {
			$node = $declaration->getNode();
			$mark = '-';
			$first = $node instanceof Closure ? $node->stmts[0] ?? null : null;
			if ($node instanceof Closure && $node->params !== []) {
				$mark = 'x';
			} elseif ($first instanceof Return_ && $first->expr !== null) {
				$mark = (new Standard())->prettyPrintExpr($first->expr);
			} elseif ($node instanceof ArrowFunction) {
				$mark = (new Standard())->prettyPrintExpr($node->expr);
			}

			$class = $declaration->getClass();

			return $declaration->getKind() . ' ' . ($declaration->getConstantExpression() ?? '-') . ' '
				. ($class !== null && $class->name !== null ? $class->name->toString() : '-') . ' ' . $mark;
		}, $declarations));
	}

}
