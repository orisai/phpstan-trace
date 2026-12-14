<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\VarLikeIdentifier;
use function array_reverse;
use function is_string;

/**
 * What an effect acts on: a base and the steps from it outwards. The base is a local variable (named, or named at run
 * time) or what no local holds: a call's result, a class of a static property, a temporary value.
 */
final class Place
{

	private Expr $expr;

	private Node $base;

	/** @var list<PlaceStep> */
	private array $steps;

	/**
	 * @param list<PlaceStep> $steps
	 */
	private function __construct(Expr $expr, Node $base, array $steps)
	{
		$this->expr = $expr;
		$this->base = $base;
		$this->steps = $steps;
	}

	public static function of(Expr $expr): self
	{
		$steps = [];
		$base = $expr;
		while (true) {
			if ($base instanceof ArrayDimFetch) {
				$steps[] = $base->dim === null
					? new PlaceStep(PlaceStep::APPEND, null, null, $base)
					: self::offset($base, $base->dim);
				$base = $base->var;
			} elseif ($base instanceof PropertyFetch || $base instanceof NullsafePropertyFetch) {
				$steps[] = new PlaceStep(
					$base instanceof PropertyFetch ? PlaceStep::PROPERTY : PlaceStep::NULLSAFE_PROPERTY,
					$base->name instanceof Identifier ? $base->name->toString() : null,
					$base->name instanceof Expr ? $base->name : null,
					$base,
				);
				$base = $base->var;
			} elseif ($base instanceof StaticPropertyFetch) {
				$steps[] = new PlaceStep(
					PlaceStep::STATIC_PROPERTY,
					$base->name instanceof VarLikeIdentifier ? $base->name->toString() : null,
					$base->name instanceof Expr ? $base->name : null,
					$base,
				);

				return new self($expr, $base->class, array_reverse($steps));
			} else {
				return new self($expr, $base, array_reverse($steps));
			}
		}
	}

	private static function offset(ArrayDimFetch $fetch, Expr $dim): PlaceStep
	{
		if ($dim instanceof String_ || $dim instanceof Int_) {
			return new PlaceStep(PlaceStep::OFFSET, $dim->value, null, $fetch);
		}

		if ($dim instanceof UnaryMinus && $dim->expr instanceof Int_) {
			return new PlaceStep(PlaceStep::OFFSET, -$dim->expr->value, null, $fetch);
		}

		return new PlaceStep(PlaceStep::OFFSET, null, $dim, $fetch);
	}

	/** The whole place as written. */
	public function getExpr(): Expr
	{
		return $this->expr;
	}

	/** A Variable, or the expression or class name the place starts from when no local holds it. */
	public function getBase(): Node
	{
		return $this->base;
	}

	public function getRootName(): ?string
	{
		return $this->base instanceof Variable && is_string($this->base->name) ? $this->base->name : null;
	}

	public function hasVariableRoot(): bool
	{
		return $this->base instanceof Variable;
	}

	/**
	 * @return list<PlaceStep>
	 */
	public function getSteps(): array
	{
		return $this->steps;
	}

	/** The global variable `$GLOBALS['x']…` names: `x`; null for another place or a key named at run time. */
	public function getGlobalName(): ?string
	{
		$first = $this->steps[0] ?? null;

		return $this->getRootName() === 'GLOBALS'
			&& $first !== null
			&& $first->getKind() === PlaceStep::OFFSET
			&& $first->getKey() !== null
				? (string) $first->getKey()
				: null;
	}

	/** Whether the place is in the global scope's variables through `$GLOBALS` (with a key named at run time too). */
	public function isInGlobals(): bool
	{
		$first = $this->steps[0] ?? null;

		return $this->getRootName() === 'GLOBALS' && $first !== null && $first->getKind() === PlaceStep::OFFSET;
	}

}
