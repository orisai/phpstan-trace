<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\Equal;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\BinaryOp\NotEqual;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Isset_;
use function array_shift;
use function array_values;
use function count;
use function spl_object_id;

/**
 * @internal
 */
final class AssumedOutcomes
{

	/** The most paths one condition splits a path into; a condition splitting into more comes whole. */
	public const MAX_SPLIT = 8;

	private ConditionOutcomes $hooks;

	public function __construct(ConditionOutcomes $hooks)
	{
		$this->hooks = $hooks;
	}

	/**
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	public function of(Expr $condition, bool $outcome, Frame $frame, array $states): array
	{
		$entering = [];
		foreach ($states as $state) {
			foreach ($this->split($condition, $outcome, $frame, $state) as $refined) {
				$entering[] = $refined;
			}
		}

		return $entering;
	}

	/**
	 * @return list<PathState>
	 */
	private function split(Expr $condition, bool $outcome, Frame $frame, PathState $state): array
	{
		if ($condition instanceof BooleanNot) {
			return $this->split($condition->expr, !$outcome, $frame, $state);
		}

		$operand = self::comparedWithBool($condition, $outcome);
		if ($operand !== null) {
			return $this->split($operand[0], $operand[1], $frame, $state);
		}

		if ($condition instanceof Isset_ && count($condition->vars) > 1) {
			$vars = $condition->vars;
			$first = array_shift($vars);
			$attributes = $condition->getAttributes();
			$condition = new BooleanAnd(new Isset_([$first], $attributes), new Isset_($vars, $attributes), $attributes);
		}

		$conjunction = $condition instanceof BooleanAnd || $condition instanceof LogicalAnd;
		if (!$conjunction && !$condition instanceof BooleanOr && !$condition instanceof LogicalOr) {
			$refined = $this->hooks->assume($condition, $outcome, $frame, $state);

			return $refined === null ? [] : [$refined];
		}

		if ($conjunction === $outcome) {
			// Both operands have the outcome the whole has: `&&` true, `||` false.
			$paths = [];
			foreach ($this->split($condition->left, $outcome, $frame, $state) as $left) {
				foreach ($this->split($condition->right, $outcome, $frame, $left) as $path) {
					$paths[] = $path;
				}
			}
		} else {
			// The left operand decides alone, or it has the other outcome and the right one decides.
			$paths = $this->split($condition->left, $outcome, $frame, $state);
			foreach ($this->split($condition->left, !$outcome, $frame, $state) as $left) {
				foreach ($this->split($condition->right, $outcome, $frame, $left) as $path) {
					$paths[] = $path;
				}
			}
		}

		$distinct = [];
		foreach ($paths as $path) {
			$distinct[spl_object_id($path)] = $path;
		}

		if (count($distinct) <= self::MAX_SPLIT) {
			return array_values($distinct);
		}

		$refined = $this->hooks->assume($condition, $outcome, $frame, $state);

		return $refined === null ? [] : [$refined];
	}

	/**
	 * The operand and its outcome of `$c == true`, `$c != false` and `$c === true` true (and `false` the other way round).
	 *
	 * @return array{Expr, bool}|null null for any other condition and for a strict comparison's other outcome, which
	 *     leaves the operand any value but one
	 */
	private static function comparedWithBool(Expr $condition, bool $outcome): ?array
	{
		if (
			!$condition instanceof Equal
			&& !$condition instanceof NotEqual
			&& !$condition instanceof Identical
			&& !$condition instanceof NotIdentical
		) {
			return null;
		}

		$literal = self::boolLiteral($condition->left);
		$operand = $condition->right;
		if ($literal === null) {
			$literal = self::boolLiteral($condition->right);
			$operand = $condition->left;
		}

		if ($literal === null) {
			return null;
		}

		$negated = $condition instanceof NotEqual || $condition instanceof NotIdentical;
		$holds = $outcome !== $negated;
		if (($condition instanceof Identical || $condition instanceof NotIdentical) && !$holds) {
			return null;
		}

		return [$operand, $holds === $literal];
	}

	private static function boolLiteral(Expr $expr): ?bool
	{
		if (!$expr instanceof ConstFetch) {
			return null;
		}

		$name = $expr->name->toLowerString();
		if ($name === 'true') {
			return true;
		}

		return $name === 'false' ? false : null;
	}

}
