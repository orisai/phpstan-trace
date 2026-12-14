<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use LogicException;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\Node\Stmt\While_;
use function array_reverse;
use function count;
use function spl_object_id;

/**
 * The statements of a body holding each node it evaluates, from the pass that built its effects: the statement lists
 * from the body to the node with the index in each, whether a statement is an earlier sibling of one on the way, the
 * loop and the try around a node; and which closure the body declares holds a node of another body.
 */
final class Structure
{

	private Node $body;

	/** @var list<array{Stmt, int|null, Node, string, int}> */
	private array $statements;

	/** @var array<int, int> */
	private array $statementOf;

	/** @var list<Declaration> */
	private array $declarations;

	/** @var array<int, list<StatementPosition>> */
	private array $chains = [];

	/**
	 * @param list<array{Stmt, int|null, Node, string, int}> $statements
	 * @param array<int, int> $statementOf
	 * @param list<Declaration> $declarations
	 */
	public function __construct(Node $body, array $statements, array $statementOf, array $declarations)
	{
		$this->body = $body;
		$this->statements = $statements;
		$this->statementOf = $statementOf;
		$this->declarations = $declarations;
	}

	/** Whether the body evaluates the node inside one of its statements (a parameter or a closure use is at the entry). */
	public function knows(Node $node): bool
	{
		$index = $this->statementOf[spl_object_id($node)] ?? null;

		return $index !== null && $this->holds($index, $node);
	}

	/**
	 * The statements holding the node, outermost first, each in its list: the node's own statement last (the node
	 * itself when it is a statement). Empty for the body.
	 *
	 * @return list<StatementPosition>
	 */
	public function chainOf(Node $node): array
	{
		if ($node === $this->body) {
			return [];
		}

		$index = $this->statementOf[spl_object_id($node)] ?? null;
		if ($index === null || !$this->holds($index, $node)) {
			throw new LogicException('The node is not evaluated inside a statement of the body.');
		}

		if (isset($this->chains[$index])) {
			return $this->chains[$index];
		}

		$chain = [];
		for ($at = $index; $at !== null; $at = $this->statements[$at][1]) {
			[$statement, , $owner, $list, $position] = $this->statements[$at];
			$chain[] = new StatementPosition($statement, $owner, $list, $position);
		}

		return $this->chains[$index] = array_reverse($chain);
	}

	/**
	 * Whether the statement is in one of the lists on the node's way from the body, before the statement there holding
	 * the node (a statement nested in an earlier one is not).
	 */
	public function isEarlierSibling(Stmt $earlier, Node $node): bool
	{
		if (!$this->knows($earlier)) {
			return false;
		}

		$own = $this->chainOf($earlier);
		$mine = $own[count($own) - 1];
		foreach ($this->chainOf($node) as $position) {
			if ($position->isInListOf($mine)) {
				return $mine->getIndex() < $position->getIndex();
			}
		}

		return false;
	}

	/** The innermost loop statement holding the node (its condition, iterated expression or body), not the node itself. */
	public function loopAround(Node $node): ?Stmt
	{
		foreach (array_reverse($this->chainOf($node)) as $position) {
			$statement = $position->getStatement();
			if (
				$statement !== $node
				&& (
					$statement instanceof Foreach_
					|| $statement instanceof For_
					|| $statement instanceof While_
					|| $statement instanceof Do_
				)
			) {
				return $statement;
			}
		}

		return null;
	}

	/**
	 * The innermost try statement holding the node; the next position on the chain says whether it is in the try, a
	 * catch (owner Catch_) or the finally (owner Finally_).
	 */
	public function tryAround(Node $node): ?TryCatch
	{
		foreach (array_reverse($this->chainOf($node)) as $position) {
			$statement = $position->getStatement();
			if ($statement !== $node && $statement instanceof TryCatch) {
				return $statement;
			}
		}

		return null;
	}

	/**
	 * The closure or arrow function the body declares whose span holds the node of another body (one level: the
	 * closures nested in it are its own declarations).
	 */
	public function closureAround(Node $node): ?Declaration
	{
		$start = $node->getStartFilePos();
		$end = $node->getEndFilePos();
		foreach ($this->declarations as $declaration) {
			$declared = $declaration->getNode();
			if (
				($declared instanceof Closure || $declared instanceof ArrowFunction)
				&& $declared !== $node
				&& $declared->getStartFilePos() <= $start
				&& $end <= $declared->getEndFilePos()
			) {
				return $declaration;
			}
		}

		return null;
	}

	private function holds(int $index, Node $node): bool
	{
		$statement = $this->statements[$index][0] ?? null;
		if ($statement === null) {
			return false;
		}

		return $statement === $node
			|| ($statement->getStartFilePos() <= $node->getStartFilePos()
				&& $node->getEndFilePos() <= $statement->getEndFilePos())
			|| $node->getStartFilePos() < 0;
	}

}
