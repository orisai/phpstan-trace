<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\Empty_;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\Isset_;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Global_;
use PhpParser\Node\Stmt\Static_;
use PhpParser\Node\Stmt\Unset_;
use function array_splice;
use function count;
use function is_array;
use function is_string;
use function spl_object_id;
use function strlen;
use function strtolower;
use function substr;

/**
 * @internal
 */
final class VariableEffectsBuilder
{

	private const SCOPE_FUNCTIONS = [
		'extract' => VariableEffect::MAY_WRITE,
		'parse_str' => VariableEffect::MAY_WRITE,
		'mb_parse_str' => VariableEffect::MAY_WRITE,
		'compact' => VariableEffect::READ,
		'get_defined_vars' => VariableEffect::READ,
	];

	private const INCLUDES = [
		Include_::TYPE_INCLUDE => 'include',
		Include_::TYPE_INCLUDE_ONCE => 'include_once',
		Include_::TYPE_REQUIRE => 'require',
		Include_::TYPE_REQUIRE_ONCE => 'require_once',
	];

	/** @var list<VariableEffect> */
	private array $effects = [];

	/** @var list<Point> */
	private array $points = [];

	/** @var array<int, Point> */
	private array $pointsByNode = [];

	/** @var array<int, array{int, int, int, int}> */
	private array $ranges = [];

	/** @var list<array{Closure|ArrowFunction, bool}> */
	private array $closures = [];

	private int $place = 0;

	private function __construct()
	{
	}

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction $node
	 */
	public static function build($node): VariableEffects
	{
		$builder = new self();
		$builder->point($node);
		foreach ($node->params as $param) {
			if ($param->var instanceof Variable && is_string($param->var->name)) {
				$builder->emit(
					$param->byRef ? VariableEffect::BIND : VariableEffect::WRITE,
					$param->var->name,
					$param->var,
					$node,
					Tier::CERTAIN,
					new Reason(Reason::PARAMETER, ($param->byRef ? '&' : '') . ($param->variadic ? '...' : '')),
				);
			}
		}

		if ($node instanceof Closure) {
			foreach ($node->uses as $use) {
				if (is_string($use->var->name)) {
					$builder->emit(
						$use->byRef ? VariableEffect::BIND : VariableEffect::WRITE,
						$use->var->name,
						$use->var,
						$node,
						Tier::CERTAIN,
						new Reason(Reason::CLOSURE_USE, $use->byRef ? 'byReference' : 'byValue'),
					);
				}
			}
		}

		if ($node instanceof ArrowFunction) {
			$entry = count($builder->effects);
			$builder->walk($node->expr);
			$builder->arrowCaptures($entry);
		} else {
			foreach ($node->stmts ?? [] as $stmt) {
				$builder->walk($stmt);
			}
		}

		return new VariableEffects($node, $builder->points, $builder->effects, $builder->ranges, $builder->closures);
	}

	// An arrow function binds by value, at its entry, every variable its body names but its parameters and `$this`.
	private function arrowCaptures(int $entry): void
	{
		$own = [];
		for ($index = 0; $index < $entry; $index++) {
			$name = $this->effects[$index]->getName();
			if ($name !== null) {
				$own[$name] = true;
			}
		}

		$captures = [];
		$captured = [];
		for ($index = $entry; $index < count($this->effects); $index++) {
			$effect = $this->effects[$index];
			$name = $effect->getName();
			if ($name === null || $name === 'this' || isset($own[$name]) || isset($captured[$name])) {
				continue;
			}

			$captured[$name] = true;
			$captures[] = new VariableEffect(
				VariableEffect::WRITE,
				$name,
				$effect->getVariable(),
				$this->points[0],
				Tier::CERTAIN,
				new Reason(Reason::ARROW_FUNCTION, 'byValue'),
				null,
				false,
			);
		}

		array_splice($this->effects, $entry, 0, $captures);
	}

	private function walk(Node $node): void
	{
		if ($node instanceof Stmt) {
			$from = count($this->effects);
			$closures = count($this->closures);
			$this->statement($node);
			$this->ranges[spl_object_id($node)] = [$from, count($this->effects), $closures, count($this->closures)];

			return;
		}

		if ($node instanceof Expr) {
			$this->expression($node);

			return;
		}

		$this->children($node);
	}

	private function children(Node $node): void
	{
		foreach ($node->getSubNodeNames() as $name) {
			// @phpstan-ignore property.dynamicName
			$sub = $node->$name;
			if ($sub instanceof Node) {
				$this->walk($sub);
			} elseif (is_array($sub)) {
				foreach ($sub as $item) {
					if ($item instanceof Node) {
						$this->walk($item);
					}
				}
			}
		}
	}

	private function statement(Stmt $stmt): void
	{
		if ($stmt instanceof Function_ || $stmt instanceof ClassLike) {
			return;
		}

		if ($stmt instanceof Foreach_) {
			$this->walk($stmt->expr);
			if ($stmt->keyVar !== null) {
				$this->assignTo($stmt->keyVar, VariableEffect::WRITE, new Reason(Reason::FOREACH, 'key'), $stmt);
			}

			$this->assignTo(
				$stmt->valueVar,
				$stmt->byRef ? VariableEffect::BIND : VariableEffect::WRITE,
				new Reason(Reason::FOREACH, 'value'),
				$stmt,
			);
			foreach ($stmt->stmts as $inner) {
				$this->walk($inner);
			}

			return;
		}

		if ($stmt instanceof For_) {
			foreach ([$stmt->init, $stmt->cond, $stmt->stmts, $stmt->loop] as $nodes) {
				foreach ($nodes as $inner) {
					$this->walk($inner);
				}
			}

			return;
		}

		if ($stmt instanceof Catch_) {
			if ($stmt->var !== null && is_string($stmt->var->name)) {
				$this->emit(
					VariableEffect::WRITE,
					$stmt->var->name,
					$stmt->var,
					$stmt,
					Tier::CERTAIN,
					new Reason(Reason::CATCH),
				);
			}

			foreach ($stmt->stmts as $inner) {
				$this->walk($inner);
			}

			return;
		}

		if ($stmt instanceof Global_) {
			foreach ($stmt->vars as $var) {
				if (!$var instanceof Variable) {
					$this->walk($var);

					continue;
				}

				if (!is_string($var->name)) {
					$this->walk($var->name);
				}

				$this->emit(
					VariableEffect::EXPOSED,
					is_string($var->name) ? $var->name : null,
					$var,
					$stmt,
					Tier::CERTAIN,
					new Reason(Reason::GLOBAL),
				);
			}

			return;
		}

		if ($stmt instanceof Static_) {
			foreach ($stmt->vars as $var) {
				if ($var->default !== null) {
					$this->walk($var->default);
				}

				if (is_string($var->var->name)) {
					$this->emit(
						VariableEffect::EXPOSED,
						$var->var->name,
						$var->var,
						$var,
						Tier::CERTAIN,
						new Reason(Reason::STATIC),
					);
				}
			}

			return;
		}

		if ($stmt instanceof Unset_) {
			foreach ($stmt->vars as $var) {
				$root = $this->place($var);
				if ($root === null) {
					$this->emit(VariableEffect::UNSET, null, null, $stmt, Tier::NEVER, new Reason(Reason::UNSET));
				} else {
					$this->written($var, $root, VariableEffect::UNSET, new Reason(Reason::UNSET), $stmt, Tier::CERTAIN);
				}
			}

			return;
		}

		$this->children($stmt);
	}

	private function expression(Expr $expr): void
	{
		if ($expr instanceof Variable) {
			if (is_string($expr->name)) {
				$this->emit(VariableEffect::READ, $expr->name, $expr, $expr, Tier::CERTAIN, new Reason(Reason::VALUE));
			} else {
				$this->walk($expr->name);
				$this->emit(VariableEffect::READ, null, $expr, $expr, Tier::POSSIBLE, new Reason(Reason::VALUE));
			}

			return;
		}

		if ($expr instanceof Assign) {
			if ($expr->var instanceof List_) {
				$this->walk($expr->expr);
				$this->listItems($expr->var, $expr);

				return;
			}

			$root = $this->place($expr->var);
			$this->walk($expr->expr);
			$this->written(
				$expr->var,
				$root,
				VariableEffect::WRITE,
				new Reason(Reason::ASSIGN),
				$expr,
				Tier::CERTAIN,
				$expr->expr,
			);

			return;
		}

		if ($expr instanceof AssignOp) {
			$reason = new Reason(Reason::ASSIGN_OPERATOR, substr($expr->getType(), strlen('Expr_AssignOp_')));
			$root = $this->place($expr->var);
			if ($expr instanceof AssignOp\Coalesce) {
				if ($root === $expr->var) {
					$this->emit(
						VariableEffect::GUARDED_READ,
						is_string($root->name) ? $root->name : null,
						$root,
						$expr,
						Tier::CERTAIN,
						$reason,
					);
				}

				$this->walk($expr->expr);
				$this->written($expr->var, $root, VariableEffect::WRITE, $reason, $expr, Tier::POSSIBLE, $expr->expr);

				return;
			}

			$this->walk($expr->expr);
			$this->written($expr->var, $root, VariableEffect::UPDATE, $reason, $expr, Tier::CERTAIN, $expr->expr);

			return;
		}

		if ($expr instanceof AssignRef) {
			$root = $this->place($expr->var);
			$this->reference($expr->expr, $expr, 'assign');
			$this->written(
				$expr->var,
				$root,
				VariableEffect::BIND,
				new Reason(Reason::REFERENCE),
				$expr,
				Tier::CERTAIN,
				$expr->expr,
			);

			return;
		}

		if (
			$expr instanceof PreInc
			|| $expr instanceof PostInc
			|| $expr instanceof PreDec
			|| $expr instanceof PostDec
		) {
			$root = $this->place($expr->var);
			$this->written(
				$expr->var,
				$root,
				VariableEffect::UPDATE,
				new Reason(Reason::INCREMENT, $expr instanceof PreInc || $expr instanceof PostInc ? '++' : '--'),
				$expr,
				Tier::CERTAIN,
			);

			return;
		}

		if ($expr instanceof Isset_) {
			foreach ($expr->vars as $var) {
				$this->guarded($var, new Reason(Reason::ISSET));
			}

			return;
		}

		if ($expr instanceof Empty_) {
			$this->guarded($expr->expr, new Reason(Reason::EMPTY));

			return;
		}

		if ($expr instanceof Coalesce) {
			$this->guarded($expr->left, new Reason(Reason::COALESCE));
			$this->walk($expr->right);

			return;
		}

		if ($expr instanceof Closure) {
			$this->closures[] = [$expr, $this->place > 0];
			foreach ($expr->uses as $use) {
				if (is_string($use->var->name)) {
					$this->emit(
						VariableEffect::EXPOSED,
						$use->var->name,
						$use->var,
						$expr,
						Tier::CERTAIN,
						new Reason(Reason::CLOSURE_USE, $use->byRef ? 'byReference' : 'byValue'),
					);
				}
			}

			return;
		}

		if ($expr instanceof ArrowFunction) {
			$this->closures[] = [$expr, $this->place > 0];
			foreach (VariableEffects::of($expr)->effects() as $effect) {
				if ($effect->getPoint()->isEntry() && $effect->getReason()->is(Reason::ARROW_FUNCTION)) {
					$this->emit(
						VariableEffect::EXPOSED,
						$effect->getName(),
						$effect->getVariable(),
						$expr,
						Tier::CERTAIN,
						new Reason(Reason::ARROW_FUNCTION, 'byValue'),
					);
				}
			}

			return;
		}

		if (
			$expr instanceof FuncCall
			|| $expr instanceof MethodCall
			|| $expr instanceof NullsafeMethodCall
			|| $expr instanceof StaticCall
			|| $expr instanceof New_
		) {
			$this->call($expr);

			return;
		}

		if ($expr instanceof Include_) {
			$this->walk($expr->expr);
			$this->emit(
				VariableEffect::MAY_WRITE,
				null,
				null,
				$expr,
				Tier::POSSIBLE,
				new Reason(Reason::INCLUDE, self::INCLUDES[$expr->type] ?? 'include'),
			);

			return;
		}

		if ($expr instanceof Eval_) {
			$this->walk($expr->expr);
			$this->emit(VariableEffect::MAY_WRITE, null, null, $expr, Tier::POSSIBLE, new Reason(Reason::EVAL));

			return;
		}

		if ($expr instanceof Array_) {
			foreach ($expr->items as $item) {
				if ($item->key !== null) {
					$this->walk($item->key);
				}

				if ($item->byRef) {
					$this->reference($item->value, $expr, 'arrayItem');
				} else {
					$this->walk($item->value);
				}
			}

			return;
		}

		$this->children($expr);
	}

	/**
	 * @param FuncCall|MethodCall|NullsafeMethodCall|StaticCall|New_ $call
	 */
	private function call(CallLike $call): void
	{
		if ($call instanceof FuncCall) {
			$kind = 'function';
			if ($call->name instanceof Expr) {
				$this->walk($call->name);
			}
		} elseif ($call instanceof MethodCall || $call instanceof NullsafeMethodCall) {
			$kind = $call instanceof MethodCall ? 'method' : 'nullsafeMethod';
			$this->walk($call->var);
			if ($call->name instanceof Expr) {
				$this->walk($call->name);
			}
		} elseif ($call instanceof StaticCall) {
			$kind = 'static';
			if ($call->class instanceof Expr) {
				$this->walk($call->class);
			}

			if ($call->name instanceof Expr) {
				$this->walk($call->name);
			}
		} else {
			$kind = 'new';
			if ($call->class instanceof Expr) {
				$this->walk($call->class);
			}
		}

		$args = [];
		foreach ($call->getRawArgs() as $arg) {
			if (!$arg instanceof Arg) {
				continue;
			}

			$args[] = $arg;
			if ($arg->name !== null) {
				$this->walk($arg->name);
			}

			if ($arg->value instanceof Variable) {
				if (!is_string($arg->value->name)) {
					$this->walk($arg->value->name);
				}

				$this->emit(
					VariableEffect::READ,
					is_string($arg->value->name) ? $arg->value->name : null,
					$arg->value,
					$arg->value,
					Tier::POSSIBLE,
					new Reason(Reason::BY_REFERENCE, $kind . ($arg->byRef ? '&' : '')),
				);
			} else {
				$this->walk($arg->value);
			}
		}

		foreach ($args as $arg) {
			$root = self::rootOf($arg->value);
			if ($root === null) {
				if ($arg->byRef) {
					$this->emit(
						VariableEffect::MAY_WRITE,
						null,
						null,
						$call,
						Tier::NEVER,
						new Reason(Reason::BY_REFERENCE, $kind . '&'),
					);
				}

				continue;
			}

			$this->emit(
				$root === $arg->value ? VariableEffect::MAY_WRITE : VariableEffect::WRITE_THROUGH,
				is_string($root->name) ? $root->name : null,
				$root,
				$call,
				Tier::POSSIBLE,
				new Reason(Reason::BY_REFERENCE, $kind . ($arg->byRef ? '&' : '')),
			);
		}

		if (!$call instanceof FuncCall || !$call->name instanceof Name) {
			return;
		}

		$function = strtolower($call->name->toString());
		$kind = self::SCOPE_FUNCTIONS[$function] ?? null;
		if ($kind === null) {
			return;
		}

		if ($call->isFirstClassCallable()) {
			$tier = Tier::NEVER;
		} elseif ($function === 'get_defined_vars') {
			$tier = Tier::CERTAIN;
		} elseif ($function === 'parse_str' || $function === 'mb_parse_str') {
			$tier = count($args) === 1 || (isset($args[0]) && $args[0]->unpack) ? Tier::POSSIBLE : Tier::NEVER;
		} else {
			$tier = Tier::POSSIBLE;
		}

		$this->emit($kind, null, null, $call, $tier, new Reason(Reason::SCOPE_BY_NAME, $function));
	}

	// A local holding the value a place is in, when the place is the local or an offset or property of what it holds.
	private static function rootOf(Expr $expr): ?Variable
	{
		while (
			$expr instanceof ArrayDimFetch
			|| $expr instanceof PropertyFetch
			|| $expr instanceof NullsafePropertyFetch
		) {
			$expr = $expr->var;
		}

		return $expr instanceof Variable ? $expr : null;
	}

	private function assignTo(Expr $target, string $kind, Reason $reason, Node $at): void
	{
		if ($target instanceof List_) {
			$this->listItems($target, $at);

			return;
		}

		$this->written($target, $this->place($target), $kind, $reason, $at, Tier::CERTAIN);
	}

	private function listItems(List_ $list, Node $at): void
	{
		foreach ($list->items as $item) {
			if ($item === null) {
				continue;
			}

			if ($item->key !== null) {
				$this->place++;
				$this->walk($item->key);
				$this->place--;
			}

			$this->assignTo(
				$item->value,
				$item->byRef ? VariableEffect::BIND : VariableEffect::WRITE,
				new Reason(Reason::LIST),
				$at,
			);
		}
	}

	// Evaluates what a written place is computed from (offsets, property names, the object a call returns) and returns
	// the local it writes or writes through.
	private function place(Expr $target): ?Variable
	{
		$this->place++;
		if ($target instanceof Variable) {
			if (!is_string($target->name)) {
				$this->walk($target->name);
			}

			$this->place--;

			return $target;
		}

		$root = $this->chain($target);
		$this->place--;

		return $root;
	}

	private function chain(Expr $expr): ?Variable
	{
		if ($expr instanceof Variable) {
			if (!is_string($expr->name)) {
				$this->walk($expr->name);
			}

			return $expr;
		}

		if ($expr instanceof ArrayDimFetch) {
			$root = $this->chain($expr->var);
			if ($expr->dim !== null) {
				$this->walk($expr->dim);
			}

			return $root;
		}

		if ($expr instanceof PropertyFetch || $expr instanceof NullsafePropertyFetch) {
			$root = $this->chain($expr->var);
			if ($expr->name instanceof Expr) {
				$this->walk($expr->name);
			}

			return $root;
		}

		if ($expr instanceof StaticPropertyFetch) {
			if ($expr->class instanceof Expr) {
				$this->walk($expr->class);
			}

			if ($expr->name instanceof Expr) {
				$this->walk($expr->name);
			}

			return null;
		}

		$this->walk($expr);

		return null;
	}

	private function written(
		Expr $target,
		?Variable $root,
		string $kind,
		Reason $reason,
		Node $at,
		int $tier,
		?Expr $value = null
	): void
	{
		if ($root === null) {
			return;
		}

		$direct = $target === $root;
		$this->emit(
			$direct ? $kind : VariableEffect::WRITE_THROUGH,
			is_string($root->name) ? $root->name : null,
			$root,
			$at,
			$tier,
			$reason,
			$direct ? $value : null,
		);
	}

	private function reference(Expr $source, Node $at, string $detail): void
	{
		if ($source instanceof Variable) {
			if (!is_string($source->name)) {
				$this->walk($source->name);
			}

			$this->emit(
				VariableEffect::BIND,
				is_string($source->name) ? $source->name : null,
				$source,
				$at,
				Tier::CERTAIN,
				new Reason(Reason::REFERENCED, $detail),
			);

			return;
		}

		if (
			$source instanceof ArrayDimFetch
			|| $source instanceof PropertyFetch
			|| $source instanceof NullsafePropertyFetch
			|| $source instanceof StaticPropertyFetch
		) {
			$root = $this->chain($source);
			if ($root !== null) {
				$this->emit(
					VariableEffect::WRITE_THROUGH,
					is_string($root->name) ? $root->name : null,
					$root,
					$at,
					Tier::POSSIBLE,
					new Reason(Reason::REFERENCED, $detail),
				);
			}

			return;
		}

		$this->walk($source);
	}

	private function guarded(Expr $expr, Reason $reason): void
	{
		if (
			!$expr instanceof Variable
			&& !$expr instanceof ArrayDimFetch
			&& !$expr instanceof PropertyFetch
			&& !$expr instanceof NullsafePropertyFetch
			&& !$expr instanceof StaticPropertyFetch
		) {
			$this->walk($expr);

			return;
		}

		$root = $this->chain($expr);
		if ($root !== null) {
			$this->emit(
				VariableEffect::GUARDED_READ,
				is_string($root->name) ? $root->name : null,
				$root,
				$root,
				Tier::CERTAIN,
				$reason,
			);
		}
	}

	private function point(Node $node): Point
	{
		$id = spl_object_id($node);
		if (!isset($this->pointsByNode[$id])) {
			$point = new Point(count($this->points), $node);
			$this->points[] = $point;
			$this->pointsByNode[$id] = $point;
		}

		return $this->pointsByNode[$id];
	}

	private function emit(
		string $kind,
		?string $name,
		?Variable $variable,
		Node $at,
		int $tier,
		Reason $reason,
		?Expr $value = null
	): void
	{
		$this->effects[] = new VariableEffect(
			$kind,
			$name,
			$variable,
			$this->point($at),
			$tier,
			$reason,
			$value,
			$this->place > 0,
		);
	}

}
