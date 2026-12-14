<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use LogicException;
use OriPhpstan\Trace\Facts\StatementPosition;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\NodeFinder;
use PHPUnit\Framework\TestCase;
use function array_map;
use function get_class;
use function implode;
use function strrchr;
use function substr;

/** The statement lists holding a node of a body, the index in each, earlier siblings, the loop, try and closure around. */
final class StructureTest extends TestCase
{

	use ParsesBodies;

	public function testTheChainOfListsFromTheBodyToTheNode(): void
	{
		$body = self::bodyOf('<?php function f($xs, $c, $form) {
			$form->a();
			foreach ($xs as $x) {
				if ($c) {
					$form["a"];
				} elseif ($x) {
					$y = 1;
					$form["b"];
				} else {
					$form["c"];
				}
			}
		}');
		$structure = VariableEffects::of($body)->structure();
		$fetches = (new NodeFinder())->findInstanceOf($body, ArrayDimFetch::class);

		self::assertSame(
			'Function_.stmts[1] Foreach_.stmts[0] If_.stmts[0]',
			self::chain($structure->chainOf($fetches[0])),
		);
		self::assertSame(
			'Function_.stmts[1] Foreach_.stmts[0] ElseIf_.stmts[1]',
			self::chain($structure->chainOf($fetches[1])),
		);
		self::assertSame(
			'Function_.stmts[1] Foreach_.stmts[0] Else_.stmts[0]',
			self::chain($structure->chainOf($fetches[2])),
		);
		self::assertSame([], $structure->chainOf($body));

		$statements = (new NodeFinder())->findInstanceOf($body, Expression::class);
		self::assertTrue($structure->isEarlierSibling($statements[0], $fetches[0]));
		self::assertTrue($structure->isEarlierSibling($statements[2], $fetches[1]), 'the elseif\'s earlier statement');
		self::assertFalse($structure->isEarlierSibling($statements[2], $fetches[2]), 'another arm');
		self::assertFalse($structure->isEarlierSibling($statements[3], $fetches[1]), 'itself');
		self::assertFalse($structure->isEarlierSibling($statements[1], $fetches[1]), 'nested in an earlier statement');

		$loop = (new NodeFinder())->findFirstInstanceOf($body, Foreach_::class);
		self::assertNotNull($loop);
		$variable = (new NodeFinder())->findFirstInstanceOf($loop, Variable::class);
		self::assertNotNull($variable);
		self::assertSame($loop, $structure->loopAround($fetches[0]));
		self::assertNull($structure->loopAround($loop));
		self::assertNull($structure->loopAround($statements[0]));
		self::assertSame($loop, $structure->loopAround($variable));
	}

	public function testTriesCasesAndClosures(): void
	{
		$body = self::bodyOf('<?php function f($form) {
			try {
				$form->a();
			} catch (E $e) {
				switch ($e) {
					case 1:
						$form->b();
				}
			} finally {
				$h = function () use ($form) { $form->c(); };
			}
		}');
		$facts = VariableEffects::of($body);
		$structure = $facts->structure();
		$calls = (new NodeFinder())->findInstanceOf($body, MethodCall::class);
		$try = (new NodeFinder())->findFirstInstanceOf($body, TryCatch::class);
		self::assertNotNull($try);

		self::assertSame('Function_.stmts[0] TryCatch.stmts[0]', self::chain($structure->chainOf($calls[0])));
		self::assertSame(
			'Function_.stmts[0] Catch_.stmts[0] Case_.stmts[0]',
			self::chain($structure->chainOf($calls[1])),
		);
		self::assertSame($try, $structure->tryAround($calls[1]));
		self::assertNull($structure->tryAround($try));
		self::assertFalse($structure->knows($calls[2]), 'the closure\'s own statement');
		$closure = (new NodeFinder())->findFirstInstanceOf($body, Closure::class);
		self::assertNotNull($closure);
		self::assertSame('Function_.stmts[0] Finally_.stmts[0]', self::chain($structure->chainOf($closure)));
		$around = $structure->closureAround($calls[2]);
		self::assertNotNull($around);
		self::assertSame($closure, $around->getNode());
		self::assertSame(
			'Closure.stmts[0]',
			self::chain($around->effects()->structure()->chainOf($calls[2])),
		);

		$this->expectException(LogicException::class);
		$structure->chainOf($calls[2]);
	}

	/**
	 * @param list<StatementPosition> $chain
	 */
	private static function chain(array $chain): string
	{
		return implode(' ', array_map(
			static fn (StatementPosition $position): string => self::short($position->getOwner()) . '.'
				. $position->getList() . '[' . $position->getIndex() . ']',
			$chain,
		));
	}

	private static function short(Node $node): string
	{
		return substr((string) strrchr('\\' . get_class($node), '\\'), 1);
	}

}
