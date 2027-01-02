<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Ir;

use OriPhpstan\Trace\Facts\VariableEffectsBuilder;
use OriPhpstan\Trace\Summary\BodyNodes;
use OriPhpstan\Trace\Summary\ScopeAccess;
use PhpParser\Node as AstNode;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Return_;
use function assert;
use function is_array;

/**
 * A statement a domain recognizer may read an effect off; the calls it contains precede it in the program. A split
 * statement has its clones, includes and nested assignments placed among its calls (Operation, Assignment).
 */
final class Leaf implements Node
{

	private Stmt $stmt;

	private bool $split;

	/** @var list<Assign|AssignRef|AssignOp>|null */
	private ?array $assignments = null;

	/** @var list<Expr>|null */
	private ?array $created = null;

	private ?bool $mayThrow = null;

	private ?int $scopeAccess = null;

	/** @var list<Expr>|null */
	private ?array $operations = null;

	private ?Expr $asserted = null;

	private bool $assertedRead = false;

	public function __construct(Stmt $stmt, bool $split = false)
	{
		$this->stmt = $stmt;
		$this->split = $split;
	}

	public function getStmt(): Stmt
	{
		return $this->stmt;
	}

	/** Whether the statement's clones, includes and nested assignments are positions of the program before the leaf. */
	public function isSplit(): bool
	{
		return $this->split;
	}

	/**
	 * The assignments the leaf completes: every one, or for a split statement only the statement's own expression.
	 *
	 * @return list<Assign|AssignRef|AssignOp>
	 */
	public function getCompleted(): array
	{
		if (!$this->split) {
			return $this->getAssignments();
		}

		$expr = $this->stmt instanceof Expression || $this->stmt instanceof Return_ ? $this->stmt->expr : null;

		return $expr instanceof Assign || $expr instanceof AssignRef || $expr instanceof AssignOp ? [$expr] : [];
	}

	/** Whether the statement itself may throw, its calls aside (VariableEffectsBuilder::cannotThrow()). */
	public function mayThrow(): bool
	{
		return $this->mayThrow ??= !VariableEffectsBuilder::cannotThrow($this->stmt);
	}

	/** How the statement reaches the locals of its body by other means than their names (ScopeAccess). */
	public function getScopeAccess(): int
	{
		return $this->scopeAccess ??= ScopeAccess::of($this->stmt);
	}

	/**
	 * The clones and includes of the statement, outside the function-likes it declares.
	 *
	 * @return list<Expr>
	 */
	public function getOperations(): array
	{
		if ($this->operations !== null) {
			return $this->operations;
		}

		$operations = [];
		foreach (BodyNodes::find([$this->stmt], static fn (AstNode $node): bool => $node instanceof Clone_
			|| $node instanceof Include_
			|| ($node instanceof FuncCall && $node->name instanceof Name && $node->name->toLowerString() === 'clone'), true) as $node) {
			assert($node instanceof Expr);
			$operations[] = $node;
		}

		return $this->operations = $operations;
	}

	/** The condition of an `assert()` the statement is, which the paths after it hold. */
	public function getAsserted(): ?Expr
	{
		if ($this->assertedRead) {
			return $this->asserted;
		}

		$this->assertedRead = true;
		$expr = $this->stmt instanceof Expression ? $this->stmt->expr : null;
		if (
			$expr instanceof FuncCall
			&& $expr->name instanceof Name
			&& $expr->name->toLowerString() === 'assert'
			&& !$expr->isPartialFunctionApplication()
			&& ($expr->args[0] ?? null) instanceof Arg
			&& !$expr->args[0]->unpack
		) {
			$this->asserted = $expr->args[0]->value;
		}

		return $this->asserted;
	}

	/**
	 * The callables the statement creates.
	 *
	 * @return list<Expr>
	 */
	public function getCreated(): array
	{
		return $this->created ??= CallableCreation::in([$this->stmt]);
	}

	/**
	 * The assignments of an expression statement or a `return`, in the order they complete, inner first, outside
	 * closures.
	 *
	 * @return list<Assign|AssignRef|AssignOp>
	 */
	public function getAssignments(): array
	{
		if ($this->assignments !== null) {
			return $this->assignments;
		}

		$found = [];
		if (($this->stmt instanceof Expression || $this->stmt instanceof Return_) && $this->stmt->expr !== null) {
			self::collect($this->stmt->expr, $found);
		}

		return $this->assignments = $found;
	}

	/**
	 * @param list<Assign|AssignRef|AssignOp> $found
	 */
	private static function collect(AstNode $node, array &$found): void
	{
		if ($node instanceof Closure || $node instanceof ArrowFunction || $node instanceof ClassLike) {
			return;
		}

		foreach ($node->getSubNodeNames() as $name) {
			// @phpstan-ignore property.dynamicName
			$sub = $node->$name;
			foreach (is_array($sub) ? $sub : [$sub] as $child) {
				if ($child instanceof AstNode) {
					self::collect($child, $found);
				}
			}
		}

		if ($node instanceof Assign || $node instanceof AssignRef || $node instanceof AssignOp) {
			$found[] = $node;
		}
	}

}
