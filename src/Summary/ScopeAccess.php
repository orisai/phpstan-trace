<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Summary;

use PhpParser\Node;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use function in_array;
use function is_string;
use function strtolower;

/**
 * A statement reaching the locals of its body by other means than their names: a variable variable, a scope function
 * (`extract()`, `compact()`, `get_defined_vars()`), code evaluated in it (`$this` too) or a file included in it.
 *
 * @internal
 */
final class ScopeAccess
{

	public const LOCALS = 1;

	public const THIS = 2;

	public const INCLUDE = 4;

	/** The statement may write locals it does not name: a variable variable, `extract()`, `parse_str()`, `eval()`. */
	public const WRITES = 8;

	public const FUNCTIONS = ['extract', 'compact', 'get_defined_vars', 'parse_str'];

	private const WRITING_FUNCTIONS = ['extract', 'parse_str'];

	private function __construct()
	{
	}

	public static function of(Stmt $stmt): int
	{
		$access = 0;
		foreach (BodyNodes::find([$stmt], static fn (Node $node): bool => true, true) as $node) {
			if ($node instanceof Variable && !is_string($node->name)) {
				$access |= self::LOCALS | self::WRITES;
			} elseif ($node instanceof Include_) {
				$access |= self::INCLUDE;
			} elseif ($node instanceof Eval_) {
				$access |= self::LOCALS | self::THIS | self::WRITES;
			} elseif (
				$node instanceof FuncCall
				&& $node->name instanceof Name
				&& in_array(strtolower($node->name->toString()), self::FUNCTIONS, true)
			) {
				$access |= self::LOCALS;
				if (
					in_array(strtolower($node->name->toString()), self::WRITING_FUNCTIONS, true)
					&& !$node->isPartialFunctionApplication()
				) {
					$access |= self::WRITES;
				}
			}
		}

		return $access;
	}

	/**
	 * @return list<Include_>
	 */
	public static function includes(Stmt $stmt): array
	{
		$includes = [];
		foreach (BodyNodes::find([$stmt], static fn (Node $node): bool => $node instanceof Include_, true) as $node) {
			if ($node instanceof Include_) {
				$includes[] = $node;
			}
		}

		return $includes;
	}

}
