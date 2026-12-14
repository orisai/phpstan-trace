<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Ir\CallableCreation;
use OriPhpstan\Trace\Summary\BodyNodes;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Global_;
use PhpParser\Node\Stmt\Static_;
use PhpParser\Node\Stmt\Unset_;
use function count;
use function in_array;
use function is_string;
use function strtolower;

/**
 * The write checks as they were before the variable effects (phpstan-trace 3cf21ef), kept for the differential test
 * until their answers are corrected: CallableComposition::isAssignedOnce()/writesOtherwise(),
 * DeclaredClasses::assignedOnce()/writes()/names()/capturesByReference(), SummaryBuilder::writesAny()/namesAny().
 */
final class LegacyWriteChecks
{

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction $node
	 */
	public static function callableCompositionAssignedOnce($node, string $name): bool
	{
		$bound = false;
		foreach ($node->getParams() as $param) {
			if ($param->var instanceof Variable && $param->var->name === $name) {
				if ($param->byRef || $param->variadic) {
					return false;
				}

				$bound = true;
			}
		}

		if ($node instanceof Closure) {
			foreach ($node->uses as $use) {
				if ($use->var->name === $name) {
					if ($use->byRef) {
						return false;
					}

					$bound = true;
				}
			}
		}

		$writes = 0;
		$plain = true;
		foreach (BodyNodes::find(
			$node instanceof ArrowFunction ? [$node->expr] : ($node->stmts ?? []),
			static fn (Node $candidate): bool => true,
		) as $candidate) {
			if (
				$candidate instanceof Assign
				&& $candidate->var instanceof Variable
				&& $candidate->var->name === $name
			) {
				$writes++;
				$plain = $plain && CallableCreation::creates($candidate->expr);

				continue;
			}

			if (
				($candidate instanceof Variable && !is_string($candidate->name))
				|| $candidate instanceof Include_
				|| $candidate instanceof Eval_
				|| ($candidate instanceof FuncCall && $candidate->name instanceof Name && in_array(
					strtolower($candidate->name->toString()),
					['extract', 'parse_str', 'get_defined_vars', 'compact'],
					true,
				))
				|| self::writesOtherwise($candidate, $name)
			) {
				$plain = false;
			}
		}

		return $plain && $writes === ($bound ? 0 : 1);
	}

	private static function writesOtherwise(Node $node, string $name): bool
	{
		$named = static fn (?Node $target): bool => $target instanceof Variable && $target->name === $name;
		if ($node instanceof AssignRef) {
			return $named($node->var) || $named($node->expr);
		}

		if ($node instanceof AssignOp || $node instanceof PreInc || $node instanceof PostInc) {
			return $named($node->var);
		}

		if ($node instanceof Arg || $node instanceof ArrayItem) {
			return $named($node->value) && ($node instanceof Arg || $node->byRef);
		}

		if ($node instanceof List_) {
			foreach ($node->items as $item) {
				if ($item !== null && $named($item->value)) {
					return true;
				}
			}

			return false;
		}

		if ($node instanceof Foreach_) {
			return $named($node->keyVar) || $named($node->valueVar);
		}

		if ($node instanceof Catch_) {
			return $named($node->var);
		}

		if ($node instanceof Global_ || $node instanceof Unset_) {
			foreach ($node->vars as $var) {
				if ($named($var)) {
					return true;
				}
			}

			return false;
		}

		if ($node instanceof Static_) {
			foreach ($node->vars as $var) {
				if ($named($var->var)) {
					return true;
				}
			}

			return false;
		}

		if ($node instanceof Closure) {
			foreach ($node->uses as $use) {
				if ($use->byRef && $named($use->var)) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction $node
	 * @return Expr|false|null
	 */
	public static function declaredClassesAssignedOnce($node, string $name)
	{
		if ($node instanceof Closure) {
			foreach ($node->uses as $use) {
				if ($use->var->name === $name) {
					return false;
				}
			}
		}

		$assignments = [];
		$other = false;
		$stmts = $node instanceof ArrowFunction ? [$node->expr] : ($node->getStmts() ?? []);
		foreach (BodyNodes::find($stmts, static fn (Node $inner): bool => true, true) as $inner) {
			if ($inner instanceof Assign && $inner->var instanceof Variable && $inner->var->name === $name) {
				$assignments[] = $inner->expr;
			} elseif (self::writes($inner, $name)) {
				$other = true;
			}
		}

		foreach ($node->params as $param) {
			if ($param->var instanceof Variable && $param->var->name === $name && $assignments !== []) {
				$other = true;
			}
		}

		if ($other || count($assignments) > 1 || self::capturesByReference($stmts, $name)) {
			return false;
		}

		if ($assignments === []) {
			return null;
		}

		return $assignments[0];
	}

	/**
	 * @param array<Node> $stmts
	 */
	private static function capturesByReference(array $stmts, string $name): bool
	{
		foreach (BodyNodes::find($stmts, static fn (Node $inner): bool => $inner instanceof Closure) as $closure) {
			if (!$closure instanceof Closure) {
				continue;
			}

			foreach ($closure->uses as $use) {
				if ($use->byRef && $use->var->name === $name) {
					return true;
				}
			}
		}

		return false;
	}

	private static function writes(Node $inner, string $name): bool
	{
		if ($inner instanceof Variable) {
			return !is_string($inner->name);
		}

		if ($inner instanceof AssignRef || $inner instanceof AssignOp) {
			return self::names($inner->var, $name);
		}

		if ($inner instanceof Assign) {
			return $inner->var instanceof List_ && self::names($inner->var, $name);
		}

		if ($inner instanceof Foreach_) {
			return self::names($inner->valueVar, $name) || ($inner->keyVar !== null && self::names(
				$inner->keyVar,
				$name,
			));
		}

		if ($inner instanceof Unset_) {
			foreach ($inner->vars as $var) {
				if (self::names($var, $name)) {
					return true;
				}
			}

			return false;
		}

		return $inner instanceof Static_ || $inner instanceof Global_
			|| ($inner instanceof FuncCall && $inner->name instanceof Name
				&& in_array(
					strtolower($inner->name->toString()),
					['extract', 'parse_str', 'compact', 'get_defined_vars'],
					true,
				));
	}

	private static function names(Expr $target, string $name): bool
	{
		if ($target instanceof Variable) {
			return $target->name === $name;
		}

		if ($target instanceof List_ || $target instanceof Array_) {
			foreach ($target->items as $item) {
				if ($item !== null && self::names($item->value, $name)) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param array<Stmt> $stmts
	 * @param list<string> $names
	 */
	public static function summaryBuilderWritesAny(array $stmts, array $names): bool
	{
		return BodyNodes::find($stmts, static fn (Node $inner): bool => self::writesAny($inner, $names), true) !== [];
	}

	/**
	 * @param list<string> $names
	 */
	private static function writesAny(Node $inner, array $names): bool
	{
		$target = null;
		if ($inner instanceof Assign || $inner instanceof AssignOp || $inner instanceof AssignRef) {
			$target = $inner->var;
		} elseif (
			$inner instanceof PreInc
			|| $inner instanceof PreDec
			|| $inner instanceof PostInc
			|| $inner instanceof PostDec
		) {
			$target = $inner->var;
		} elseif ($inner instanceof Foreach_) {
			return self::namesAny($inner->valueVar, $names) || ($inner->keyVar !== null && self::namesAny(
				$inner->keyVar,
				$names,
			));
		} elseif ($inner instanceof Unset_ || $inner instanceof Global_ || $inner instanceof Static_) {
			return true;
		} elseif ($inner instanceof Arg) {
			return $inner->byRef;
		} elseif ($inner instanceof FuncCall) {
			foreach ($inner->getRawArgs() as $arg) {
				if ($arg instanceof Arg && $arg->value instanceof Variable && self::namesAny($arg->value, $names)) {
					return true;
				}
			}
		}

		return $target !== null && self::namesAny($target, $names);
	}

	/**
	 * @param list<string> $names
	 */
	private static function namesAny(Expr $target, array $names): bool
	{
		foreach (BodyNodes::find(
			[$target],
			static fn (Node $inner): bool => $inner instanceof Variable,
		) as $variable) {
			if (
				!$variable instanceof Variable
				|| !is_string($variable->name)
				|| in_array($variable->name, $names, true)
			) {
				return true;
			}
		}

		return false;
	}

}
