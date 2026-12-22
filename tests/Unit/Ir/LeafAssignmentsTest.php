<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Ir;

use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Ir\Leaf;
use OriPhpstan\Trace\Summary\BodyNodes;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PHPStan\Parser\Parser;
use PHPStan\Parser\ParserErrorsException;
use PHPStan\Testing\PHPStanTestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function array_keys;
use function assert;
use function basename;
use function count;
use function in_array;
use function preg_match;
use function sprintf;

/**
 * The assignments the composer runs are those the facts record: the same ones, in the order they complete.
 */
final class LeafAssignmentsTest extends PHPStanTestCase
{

	public function testALeafListsTheVariableAssignmentsOfTheFacts(): void
	{
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);
		$compared = 0;
		foreach ([__DIR__ . '/../../../src', __DIR__ . '/../Fixtures', __DIR__ . '/../Facts/Fixtures'] as $directory) {
			foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory)) as $file) {
				assert($file instanceof SplFileInfo);
				if ($file->getExtension() !== 'php' || preg_match('~8\d(?:\.php$|/)~', $file->getPathname()) === 1) {
					continue;
				}

				try {
					$stmts = $parser->parseFile($file->getPathname());
				} catch (ParserErrorsException $newerSyntax) {
					continue;
				}

				$bodies = (new NodeFinder())->find(
					$stmts,
					static fn (Node $node): bool => $node instanceof ClassMethod
						|| $node instanceof Function_
						|| $node instanceof Closure
						|| $node instanceof ArrowFunction,
				);
				foreach ($bodies as $body) {
					assert(
						$body instanceof ClassMethod
						|| $body instanceof Function_
						|| $body instanceof Closure
						|| $body instanceof ArrowFunction,
					);
					$listed = self::listed($body);
					$compared += count($listed);
					self::assertSame(
						$listed,
						self::recorded($body, $listed),
						sprintf('%s:%d', basename($file->getPathname()), $body->getStartLine()),
					);
				}
			}
		}

		self::assertGreaterThan(1_000, $compared);
	}

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction $body
	 * @return list<int> by position in the file
	 */
	private static function listed(Node $body): array
	{
		$statements = $body instanceof ArrowFunction
			? [new Expression($body->expr)]
			: BodyNodes::find(
				$body->stmts ?? [],
				static fn (Node $node): bool => $node instanceof Expression || $node instanceof Return_,
				true,
			);
		$listed = [];
		foreach ($statements as $statement) {
			assert($statement instanceof Expression || $statement instanceof Return_);
			foreach ((new Leaf($statement))->getAssignments() as $assignment) {
				if ($assignment->var instanceof Variable) {
					$listed[] = $assignment->var->getStartFilePos();
				}
			}
		}

		return $listed;
	}

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction $body
	 * @param list<int> $listed those of a condition or a loop's header are in no leaf of their own
	 * @return list<int>
	 */
	private static function recorded(Node $body, array $listed): array
	{
		$completed = [];
		foreach (VariableEffects::of($body)->effects() as $effect) {
			$node = $effect->getPoint()->getNode();
			if (
				($node instanceof Assign || $node instanceof AssignRef || $node instanceof AssignOp)
				&& $node->var instanceof Variable
				&& in_array($node->var->getStartFilePos(), $listed, true)
			) {
				unset($completed[$node->var->getStartFilePos()]);
				$completed[$node->var->getStartFilePos()] = true;
			}
		}

		return array_keys($completed);
	}

}
