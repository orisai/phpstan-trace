<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Comment\Doc;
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
use PhpParser\Node\Expr\BinaryOp\Concat;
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
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\Class_;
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
use function in_array;
use function is_array;
use function is_string;
use function ltrim;
use function preg_match_all;
use function preg_replace;
use function spl_object_id;
use function strlen;
use function strtolower;
use function substr;
use function trim;
use const PREG_SET_ORDER;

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

	private const CALLED_BY_NAME = [
		'extract',
		'parse_str',
		'mb_parse_str',
		'compact',
		'get_defined_vars',
		'func_get_args',
		'func_get_arg',
		'assert',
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

	/** @var list<VariableEffect> */
	private array $annotations = [];

	/** @var array<int, true> */
	private array $docs = [];

	/** @var list<VariableEffect> */
	private array $globals = [];

	/** @var list<Declaration> */
	private array $declarations = [];

	/** @var ClassMethod|Function_|Closure|ArrowFunction */
	private $body;

	private ?int $phpVersionId;

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction $body
	 */
	private function __construct($body, ?int $phpVersionId)
	{
		$this->body = $body;
		$this->phpVersionId = $phpVersionId;
	}

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction $node
	 */
	public static function build($node, ?int $phpVersionId): VariableEffects
	{
		$builder = new self($node, $phpVersionId);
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
					null,
					$param->var,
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
						null,
						$use->var,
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

		return new VariableEffects(
			$node,
			$phpVersionId,
			$builder->points,
			$builder->effects,
			$builder->ranges,
			$builder->closures,
			$builder->annotations,
			$builder->globals,
			$builder->declarations,
		);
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
				$effect->getVariable(),
			);
		}

		array_splice($this->effects, $entry, 0, $captures);
	}

	private function walk(Node $node): void
	{
		if ($node->hasAttribute('comments')) {
			$this->annotate($node);
		}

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
		if ($stmt instanceof Function_) {
			$this->declarations[] = new Declaration(Declaration::FUNCTION, $stmt, null, false, $this->phpVersionId);

			return;
		}

		if ($stmt instanceof ClassLike) {
			$this->declareMethods($stmt);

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
					null,
					$var,
				);
				$this->globals[] = new VariableEffect(
					VariableEffect::BIND,
					is_string($var->name) ? $var->name : null,
					$var,
					$this->point($stmt),
					Tier::CERTAIN,
					new Reason(Reason::GLOBAL),
					null,
					false,
					$var,
					true,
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
						null,
						$var->var,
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
					$this->written($var, null, VariableEffect::UNSET, new Reason(Reason::UNSET), $stmt, Tier::CERTAIN);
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
			$this->read($expr, $expr);

			return;
		}

		if (
			$expr instanceof ArrayDimFetch
			|| $expr instanceof PropertyFetch
			|| $expr instanceof NullsafePropertyFetch
		) {
			$this->readChain($expr);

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
			$this->declarations[] = new Declaration(
				Declaration::CLOSURE,
				$expr,
				null,
				$this->place > 0,
				$this->phpVersionId,
			);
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
			$this->declarations[] = new Declaration(
				Declaration::ARROW_FUNCTION,
				$expr,
				null,
				$this->place > 0,
				$this->phpVersionId,
			);
			foreach (VariableEffects::of($expr, $this->phpVersionId)->effects() as $effect) {
				if ($effect->getPoint()->isEntry() && $effect->getReason()->is(Reason::ARROW_FUNCTION)) {
					$this->emit(
						VariableEffect::EXPOSED,
						$effect->getName(),
						$effect->getVariable(),
						$expr,
						Tier::CERTAIN,
						new Reason(Reason::ARROW_FUNCTION, 'byValue'),
						null,
						$effect->getVariable(),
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
		$cloneWith = false;
		if ($call instanceof FuncCall) {
			$kind = 'function';
			if ($call->name instanceof Expr) {
				$this->walk($call->name);
			} else {
				$cloneWith = $call->name->toLowerString() === 'clone' && !$call->isFirstClassCallable();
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
			} elseif ($call->class instanceof Class_) {
				$this->declareMethods($call->class);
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
					$cloneWith ? Tier::CERTAIN : Tier::POSSIBLE,
					$cloneWith
						? new Reason(Reason::CLONE_WITH)
						: new Reason(Reason::BY_REFERENCE, $kind . ($arg->byRef ? '&' : '')),
					null,
					$arg->value,
				);
				if ($arg->value->name === 'GLOBALS') {
					$this->global(
						VariableEffect::READ,
						null,
						$arg->value,
						$arg->value,
						Tier::CERTAIN,
						new Reason(Reason::GLOBALS),
					);
				}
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

				if (!$cloneWith && self::isPlace($arg->value)) {
					$this->emit(
						VariableEffect::STORE,
						null,
						null,
						$call,
						Tier::POSSIBLE,
						new Reason(Reason::BY_REFERENCE, $kind . ($arg->byRef ? '&' : '')),
						null,
						$arg->value,
					);
				}

				continue;
			}

			$this->emit(
				$root === $arg->value ? VariableEffect::MAY_WRITE : VariableEffect::WRITE_THROUGH,
				is_string($root->name) ? $root->name : null,
				$root,
				$call,
				$cloneWith ? Tier::NEVER : Tier::POSSIBLE,
				new Reason(Reason::BY_REFERENCE, $kind . ($arg->byRef ? '&' : '')),
				null,
				$arg->value,
			);
			if (!$cloneWith) {
				$this->globalWrite(
					$arg->value,
					VariableEffect::MAY_WRITE,
					$call,
					Tier::POSSIBLE,
					new Reason(Reason::BY_REFERENCE, $kind),
				);
			}
		}

		if (!$call instanceof FuncCall || !$call->name instanceof Name || $call->isFirstClassCallable()) {
			if ($call instanceof FuncCall && $call->name instanceof Name) {
				$function = strtolower($call->name->toString());
				if (isset(self::SCOPE_FUNCTIONS[$function])) {
					$this->emit(
						self::SCOPE_FUNCTIONS[$function],
						null,
						null,
						$call,
						Tier::NEVER,
						new Reason(Reason::SCOPE_BY_NAME, $function),
					);
				}
			}

			return;
		}

		$function = strtolower($call->name->toString());
		if ($function === 'call_user_func' || $function === 'call_user_func_array') {
			$this->callUserFunc($call, $function, $args);

			return;
		}

		$this->scopeFunction($call, $function, $args, new Reason(Reason::SCOPE_BY_NAME, $function), true);
	}

	// What a function reaching its caller's scope by name does there (`extract()`, `compact()`, `assert('code')`,
	// `func_get_args()`, …), called directly or through `call_user_func()` with its arguments.

	/**
	 * @param list<Arg> $args
	 */
	private function scopeFunction(FuncCall $call, string $function, array $args, Reason $reason, bool $direct): void
	{
		if ($function === 'assert') {
			$this->assertCode($call, $args[0] ?? null, $direct ? new Reason(Reason::ASSERT) : $reason);

			return;
		}

		if ($function === 'func_get_args' || $function === 'func_get_arg') {
			$this->functionArguments(
				$call,
				$function,
				$args,
				$direct ? new Reason(Reason::FUNC_GET_ARGS, $function) : $reason,
			);

			return;
		}

		$kind = self::SCOPE_FUNCTIONS[$function] ?? null;
		if ($kind === null) {
			return;
		}

		if ($function === 'get_defined_vars') {
			$this->emit($kind, null, null, $call, Tier::CERTAIN, $reason);

			return;
		}

		if ($function === 'parse_str' || $function === 'mb_parse_str') {
			$this->emit(
				$kind,
				null,
				null,
				$call,
				count($args) === 1 || (isset($args[0]) && $args[0]->unpack) ? $this->belowPhp8(
					Tier::POSSIBLE,
				) : Tier::NEVER,
				$reason,
			);

			return;
		}

		if ($function !== 'compact') {
			$this->emit($kind, null, null, $call, Tier::POSSIBLE, $reason);

			return;
		}

		$names = [];
		$literal = true;
		foreach ($args as $arg) {
			$literal = !$arg->unpack && $arg->name === null && self::compacted($arg->value, $names) && $literal;
		}

		// Of literal names, compact() reads exactly those; the read of every variable stays for the older checks.
		if (!$literal || $direct) {
			$this->emit($kind, null, null, $call, $literal ? Tier::NEVER : Tier::POSSIBLE, $reason);
		}

		foreach ($names as $name => $_) {
			$this->emit(VariableEffect::READ, (string) $name, null, $call, Tier::CERTAIN, $reason);
		}
	}

	/**
	 * @param array<array-key, true> $names
	 */
	private static function compacted(Expr $value, array &$names): bool
	{
		if ($value instanceof String_) {
			$names[$value->value] = true;

			return true;
		}

		if (!$value instanceof Array_) {
			return false;
		}

		$literal = true;
		foreach ($value->items as $item) {
			$literal = !$item->unpack && !$item->byRef && self::compacted($item->value, $names) && $literal;
		}

		return $literal;
	}

	// Code given to assert() as a string is evaluated in the caller's scope below PHP 8.0 (when assertions are
	// compiled and active); from PHP 8.0 a string is an ordinary value.
	private function assertCode(FuncCall $call, ?Arg $code, Reason $reason): void
	{
		if ($code === null || $code->unpack) {
			return;
		}

		$value = $code->value;
		if (!$value instanceof String_ && !$value instanceof InterpolatedString && !$value instanceof Concat) {
			return;
		}

		$tier = $this->belowPhp8(Tier::POSSIBLE);
		$this->emit(VariableEffect::READ, null, null, $call, $tier, $reason);
		$this->emit(VariableEffect::MAY_WRITE, null, null, $call, $tier, $reason);
	}

	// func_get_args() reads every parameter's current value, func_get_arg(n) the n-th (any, of a computed n).

	/**
	 * @param list<Arg> $args
	 */
	private function functionArguments(FuncCall $call, string $function, array $args, Reason $reason): void
	{
		$params = $this->body->params;
		$index = null;
		if ($function === 'func_get_arg') {
			$value = isset($args[0]) && !$args[0]->unpack ? $args[0]->value : null;
			$index = $value instanceof Int_ ? $value->value : -1;
		}

		foreach ($params as $position => $param) {
			if (!$param->var instanceof Variable || !is_string($param->var->name)) {
				continue;
			}

			$certain = $index === null || $index === $position || ($param->variadic && $index >= $position);
			if (!$certain && $index !== -1) {
				continue;
			}

			$this->emit(
				VariableEffect::READ,
				$param->var->name,
				null,
				$call,
				$certain ? Tier::CERTAIN : Tier::POSSIBLE,
				$reason,
			);
		}
	}

	// call_user_func() and call_user_func_array() of a literal function name are compiled as a direct call when the
	// name is resolved at compile time (zend_compile_func_cuf() and zend_compile_func_cufa() of Zend/zend_compile.c,
	// tried only for a fully qualified call or outside a namespace), so a scope function runs in the caller's scope.
	// Otherwise the call is dynamic, which PHP 7.1 forbids for these functions (zend_forbid_dynamic_call(): a warning
	// before PHP 8.0, an Error since).

	/**
	 * @param list<Arg> $args
	 */
	private function callUserFunc(FuncCall $call, string $caller, array $args): void
	{
		$first = $args[0] ?? null;
		if ($first === null || $first->unpack || !$first->value instanceof String_) {
			return;
		}

		$name = $first->value->value;
		$function = strtolower(ltrim($name, '\\'));
		if (!in_array($function, self::CALLED_BY_NAME, true)) {
			return;
		}

		$compiled = $name[0] !== '\\'
			&& ($call->name instanceof FullyQualified || !$call->name->hasAttribute('namespacedName'));
		$reason = new Reason(Reason::CALL_USER_FUNC, $function);
		if (!$compiled) {
			$this->scopeByName(
				$call,
				$function,
				$this->phpVersionId === null || $this->phpVersionId < 70_100 ? Tier::POSSIBLE : Tier::NEVER,
				$reason,
			);

			return;
		}

		$passed = [];
		if ($caller === 'call_user_func') {
			foreach ($args as $index => $arg) {
				if ($index > 0) {
					$passed[] = $arg;
				}
			}
		} else {
			$array = $args[1] ?? null;
			if ($array === null || $array->unpack || !$array->value instanceof Array_) {
				$this->scopeByName($call, $function, Tier::POSSIBLE, $reason);

				return;
			}

			foreach ($array->value->items as $item) {
				$passed[] = new Arg($item->value, false, $item->unpack, $item->getAttributes());
			}
		}

		$this->scopeFunction($call, $function, $passed, $reason, false);
	}

	// A scope function whose arguments are not known reads or may write every variable.
	private function scopeByName(FuncCall $call, string $function, int $tier, Reason $reason): void
	{
		if (in_array($function, ['compact', 'get_defined_vars', 'func_get_args', 'func_get_arg', 'assert'], true)) {
			$this->emit(VariableEffect::READ, null, null, $call, $tier, $reason);
		}

		if (in_array($function, ['extract', 'parse_str', 'mb_parse_str', 'assert'], true)) {
			$this->emit(VariableEffect::MAY_WRITE, null, null, $call, $tier, $reason);
		}
	}

	private function belowPhp8(int $tier): int
	{
		return $this->phpVersionId === null || $this->phpVersionId < 80_000 ? $tier : Tier::NEVER;
	}

	private function declareMethods(ClassLike $class): void
	{
		foreach ($class->getMethods() as $method) {
			$this->declarations[] = new Declaration(Declaration::METHOD, $method, $class, false, $this->phpVersionId);
		}
	}

	private function annotate(Node $node): void
	{
		foreach ($node->getComments() as $comment) {
			$id = spl_object_id($comment);
			if (!$comment instanceof Doc || isset($this->docs[$id])) {
				continue;
			}

			$this->docs[$id] = true;
			if (
				preg_match_all(
					'~@((?:phpstan-|psalm-)?var)\s([^\n]*?)\$(\w+)(?=([^\n]*))~',
					$comment->getText(),
					$matches,
					PREG_SET_ORDER,
				) === 0
			) {
				continue;
			}

			foreach ($matches as [, $tag, $before, $name, $after]) {
				$type = trim($before);
				if ($type === '') {
					$type = trim((string) preg_replace('~\s.*|\*/.*~', '', ltrim($after)));
				}

				$this->annotations[] = new VariableEffect(
					VariableEffect::ANNOTATED,
					$name,
					null,
					$this->point($node),
					Tier::CERTAIN,
					new Reason(Reason::VAR_TAG, $tag),
					null,
					false,
					null,
					false,
					$type === '' ? null : $type,
				);
			}
		}
	}

	// A read of a local, the root of a fetch chain or alone.
	private function read(Variable $variable, Expr $place): void
	{
		if (is_string($variable->name)) {
			$this->emit(
				VariableEffect::READ,
				$variable->name,
				$variable,
				$variable,
				Tier::CERTAIN,
				new Reason(Reason::VALUE),
				null,
				$place,
			);
			if ($variable->name === 'GLOBALS') {
				if ($place === $variable) {
					$this->global(
						VariableEffect::READ,
						null,
						$variable,
						$variable,
						Tier::CERTAIN,
						new Reason(Reason::GLOBALS),
					);
				} else {
					$this->globalAccess(
						$place,
						VariableEffect::READ,
						$variable,
						Tier::CERTAIN,
						new Reason(Reason::VALUE),
					);
				}
			}
		} else {
			$this->walk($variable->name);
			$this->emit(
				VariableEffect::READ,
				null,
				$variable,
				$variable,
				Tier::POSSIBLE,
				new Reason(Reason::VALUE),
				null,
				$place,
			);
		}
	}

	/**
	 * @param ArrayDimFetch|PropertyFetch|NullsafePropertyFetch $expr
	 */
	private function readChain(Expr $expr): void
	{
		$chain = [];
		$base = $expr;
		while (
			$base instanceof ArrayDimFetch
			|| $base instanceof PropertyFetch
			|| $base instanceof NullsafePropertyFetch
		) {
			$chain[] = $base;
			$base = $base->var;
		}

		if ($base instanceof Variable) {
			if ($base->hasAttribute('comments')) {
				$this->annotate($base);
			}

			$this->read($base, $expr);
		} else {
			$this->walk($base);
		}

		for ($index = count($chain) - 1; $index >= 0; $index--) {
			$link = $chain[$index];
			if ($link instanceof ArrayDimFetch) {
				if ($link->dim !== null) {
					$this->walk($link->dim);
				}
			} elseif ($link->name instanceof Expr) {
				$this->walk($link->name);
			}
		}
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

	// An offset, property or static property of something: a place a by-reference argument can write.
	private static function isPlace(Expr $expr): bool
	{
		return $expr instanceof ArrayDimFetch
			|| $expr instanceof PropertyFetch
			|| $expr instanceof NullsafePropertyFetch
			|| $expr instanceof StaticPropertyFetch;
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
			if (self::isPlace($target)) {
				$this->emit(VariableEffect::STORE, null, null, $at, $tier, $reason, null, $target);
			}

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
			$target,
		);
		$this->globalWrite($target, $kind, $at, $tier, $reason, $value);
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
				null,
				$source,
			);

			return;
		}

		if (self::isPlace($source)) {
			$root = $this->chain($source);
			if ($root !== null) {
				$this->emit(
					VariableEffect::WRITE_THROUGH,
					is_string($root->name) ? $root->name : null,
					$root,
					$at,
					Tier::POSSIBLE,
					new Reason(Reason::REFERENCED, $detail),
					null,
					$source,
				);
				$this->globalWrite(
					$source,
					VariableEffect::BIND,
					$at,
					Tier::CERTAIN,
					new Reason(Reason::REFERENCED, $detail),
				);
			}

			return;
		}

		$this->walk($source);
	}

	private function guarded(Expr $expr, Reason $reason): void
	{
		if (!$expr instanceof Variable && !self::isPlace($expr)) {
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
				null,
				$expr,
			);
			$this->globalAccess($expr, VariableEffect::GUARDED_READ, $root, Tier::CERTAIN, $reason);
		}
	}

	// A write of a place in `$GLOBALS` is the same effect on the global variable its first key names (a write through
	// it when the place is deeper).
	private function globalWrite(
		Expr $place,
		string $kind,
		Node $at,
		int $tier,
		Reason $reason,
		?Expr $value = null
	): void
	{
		$first = self::globalsOffset($place);
		if ($first === null) {
			return;
		}

		$direct = $first === $place;
		$this->global(
			$direct ? $kind : VariableEffect::WRITE_THROUGH,
			$first,
			$place,
			$at,
			$tier,
			$reason,
			$direct ? $value : null,
		);
	}

	private function globalAccess(Expr $place, string $kind, Node $at, int $tier, Reason $reason): void
	{
		$first = self::globalsOffset($place);
		if ($first !== null) {
			$this->global($kind, $first, $place, $at, $tier, $reason);
		}
	}

	// The `$GLOBALS[k]` a place is in.
	private static function globalsOffset(Expr $place): ?ArrayDimFetch
	{
		$offset = null;
		while (
			$place instanceof ArrayDimFetch
			|| $place instanceof PropertyFetch
			|| $place instanceof NullsafePropertyFetch
		) {
			if ($place instanceof ArrayDimFetch && $place->var instanceof Variable && $place->var->name === 'GLOBALS') {
				$offset = $place;
			}

			$place = $place->var;
		}

		return $offset !== null && $offset->dim !== null ? $offset : null;
	}

	/**
	 * @param ArrayDimFetch|Variable $access
	 */
	private function global(
		string $kind,
		?Expr $access,
		Expr $place,
		Node $at,
		int $tier,
		Reason $reason,
		?Expr $value = null
	): void
	{
		$name = null;
		$variable = null;
		if ($access instanceof ArrayDimFetch) {
			$key = Place::of($access)->getGlobalName();
			$name = $key;
			$variable = $access->var;
		}

		$this->globals[] = new VariableEffect(
			$kind,
			$name,
			$variable instanceof Variable ? $variable : null,
			$this->point($at),
			$tier,
			$reason,
			$value,
			$this->place > 0,
			$place,
			true,
		);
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
		?Expr $value = null,
		?Expr $place = null
	): int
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
			$place,
		);

		return count($this->effects) - 1;
	}

}
