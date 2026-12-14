<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\VariableEffect;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Comment\Doc;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use function array_map;
use function file_get_contents;
use function getenv;
use function is_array;
use function is_string;
use function ksort;
use function preg_match_all;
use function spl_object_id;
use function sprintf;

/**
 * A doc tag naming a variable is annotated at the node PHP-Parser hands the comment to, wherever the body evaluates
 * it: a statement, an expression, an argument, an array or list item, a match arm, a parameter or closure use, a
 * static or global variable, a branch, a case, a catch or finally.
 */
final class AnnotationCoverageTest extends TestCase
{

	use ParsesBodies;

	public function testADocTagIsAnnotatedAtTheNodeCarryingItInEvaluationOrder(): void
	{
		$body = self::mainOf('<?php
			f(/** @var int $a */ $x);
			$y = match (1) { /** @var int $b */ 1 => 2 };
			$z = [
				/** @var int $c */
				1,
			];
			$q = /** @var int $d */ $p + 1;
			g(name: /** @var int $e */ $x);
			foreach ($l as /** @var int $f */ $k => [$v, /** @var int $g */ $w]) {}
			if ($a) {} /** @var int $h */ elseif ($b) {} /** @var int $i */ else {}
			switch ($a) { /** @var int $j */ case 1: break; }
			try {} /** @var int $k */ catch (E /** @var int $l */ $e) {} /** @var int $m */ finally {}
			isset(/** @var int $n */ $o);
			$r = &/** @var int $s */ $t;
			$cl = function (/** @var int $inner */ $p) use (/** @var int $used */ $u) {};
			class H { public int $p { set (/** @var int $hooked */ $v) { /** @var int $set */ $w = $v; } } }
		');
		$effects = VariableEffects::of($body);
		$flow = $effects->flow();
		$described = [];
		$last = -1;
		foreach ($effects->annotations() as $annotation) {
			$node = $annotation->getPoint()->getNode();
			$described[] = sprintf('$%s %s@%d', $annotation->getName(), $node->getType(), $node->getStartLine());
			self::assertGreaterThan($last, $annotation->getPoint()->getId());
			$last = $annotation->getPoint()->getId();
			$flow->before($node);
			$flow->after($node);
		}

		self::assertSame(
			[
				'$a Arg@2',
				'$b MatchArm@3',
				'$c ArrayItem@6',
				'$d Expr_BinaryOp_Plus@8',
				'$e Expr_Variable@9',
				'$f Expr_Variable@10',
				'$g ArrayItem@10',
				'$h Stmt_ElseIf@11',
				'$i Stmt_Else@11',
				'$j Stmt_Case@12',
				'$k Stmt_Catch@13',
				'$l Expr_Variable@13',
				'$m Stmt_Finally@13',
				'$n Expr_Variable@14',
				'$s Expr_Variable@15',
			],
			$described,
		);

		$closure = $effects->declarations()[0]->effects();
		self::assertSame(
			['$inner Param@16', '$used ClosureUse@16'],
			array_map(
				static fn (VariableEffect $annotation): string => sprintf(
					'$%s %s@%d',
					$annotation->getName(),
					$annotation->getPoint()->getNode()->getType(),
					$annotation->getPoint()->getNode()->getStartLine(),
				),
				$closure->annotations(),
			),
		);
		self::assertSame(0, $closure->flow()->before($closure->annotations()[0]->getPoint()->getNode()));

		$hook = $effects->declarations()[1]->effects();
		self::assertSame(
			['$hooked Param@17', '$set Stmt_Expression@17'],
			array_map(
				static fn (VariableEffect $annotation): string => sprintf(
					'$%s %s@%d',
					$annotation->getName(),
					$annotation->getPoint()->getNode()->getType(),
					$annotation->getPoint()->getNode()->getStartLine(),
				),
				$hook->annotations(),
			),
		);
	}

	public function testEveryDocTagOfTheCorpusIsAnnotatedOnce(): void
	{
		$vendor = getenv('COMPOSER_VENDOR_DIR');
		$parser = (new ParserFactory())->createForNewestSupportedVersion();
		$finder = new NodeFinder();
		$differences = [];
		$tags = 0;
		foreach (SelectionDifferentialTest::files([
			__DIR__ . '/../Fixtures',
			__DIR__ . '/../../../src',
			__DIR__ . '/../../../' . (is_string($vendor) && $vendor !== '' ? $vendor : 'vendor'),
		]) as $file) {
			$code = file_get_contents($file);
			try {
				$stmts = $code === false ? null : $parser->parse($code);
			} catch (Error $e) {
				$stmts = null;
			}

			if ($stmts === null) {
				continue;
			}

			$bodies = [new Function_('{main}', ['stmts' => $stmts])];
			foreach ($finder->find($stmts, static fn (Node $node): bool => $node instanceof ClassMethod
					|| $node instanceof Function_
					|| $node instanceof Closure
					|| $node instanceof ArrowFunction
					|| $node instanceof PropertyHook) as $body) {
				$bodies[] = $body;
			}

			foreach ($bodies as $body) {
				if (
					!$body instanceof ClassMethod
					&& !$body instanceof Function_
					&& !$body instanceof Closure
					&& !$body instanceof ArrowFunction
					&& !$body instanceof PropertyHook
				) {
					continue;
				}

				foreach (self::check($body, $file, $tags) as $difference) {
					$differences[] = $difference;
				}
			}
		}

		self::assertSame([], $differences);
		self::assertGreaterThan(200, $tags);
	}

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction|PropertyHook $body
	 * @return list<string>
	 */
	private static function check($body, string $file, int &$tags): array
	{
		$own = [];
		foreach ($body->getParams() as $param) {
			$own[] = $param;
		}

		if ($body instanceof Closure) {
			foreach ($body->uses as $use) {
				$own[] = $use;
			}
		}

		if ($body instanceof ArrowFunction) {
			$own[] = $body->expr;
		} elseif ($body instanceof PropertyHook) {
			foreach (is_array($body->body) ? $body->body : [$body->body] as $stmt) {
				if ($stmt !== null) {
					$own[] = $stmt;
				}
			}
		} else {
			foreach ($body->stmts ?? [] as $stmt) {
				$own[] = $stmt;
			}
		}

		$expected = [];
		foreach ($own as $node) {
			self::collect($node, $expected);
		}

		$actual = [];
		foreach (VariableEffects::of($body)->annotations() as $annotation) {
			$key = self::key($annotation->getPoint()->getNode(), (string) $annotation->getName());
			$actual[$key] = ($actual[$key] ?? 0) + 1;
			$tags++;
		}

		ksort($expected);
		ksort($actual);
		$differences = [];
		foreach ($expected + $actual as $key => $_) {
			if (($expected[$key] ?? 0) !== ($actual[$key] ?? 0)) {
				$differences[] = sprintf(
					'%s:%d %s expected %d, annotated %d',
					$file,
					$body->getStartLine(),
					$key,
					$expected[$key] ?? 0,
					$actual[$key] ?? 0,
				);
			}
		}

		return $differences;
	}

	/**
	 * @param array<string, int> $expected
	 */
	private static function collect(Node $node, array &$expected): void
	{
		if ($node instanceof AttributeGroup) {
			return;
		}

		foreach ($node->getComments() as $comment) {
			if (
				$comment instanceof Doc
				&& preg_match_all('~@((?:phpstan-|psalm-)?var)\s([^\n]*?)\$(\w+)~', $comment->getText(), $matches) > 0
			) {
				foreach ($matches[3] as $name) {
					$key = self::key($node, $name);
					$expected[$key] = ($expected[$key] ?? 0) + 1;
				}
			}
		}

		if ($node instanceof FunctionLike || $node instanceof ClassLike) {
			return;
		}

		foreach ($node->getSubNodeNames() as $name) {
			// @phpstan-ignore property.dynamicName
			$sub = $node->$name;
			foreach (is_array($sub) ? $sub : [$sub] as $item) {
				if ($item instanceof Node) {
					self::collect($item, $expected);
				}
			}
		}
	}

	private static function key(Node $node, string $name): string
	{
		return sprintf('%s@%d#%d $%s', $node->getType(), $node->getStartLine(), spl_object_id($node), $name);
	}

}
