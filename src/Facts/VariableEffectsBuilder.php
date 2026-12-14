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
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\BinaryOp\Pipe;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Empty_;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\Exit_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\Isset_;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\Match_;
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
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\UnaryPlus;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Name\Relative;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Break_;
use PhpParser\Node\Stmt\Case_;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Continue_;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\Else_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Finally_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Global_;
use PhpParser\Node\Stmt\Goto_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Label;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Static_;
use PhpParser\Node\Stmt\Switch_;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\Node\Stmt\Unset_;
use PhpParser\Node\Stmt\While_;
use function array_map;
use function array_pop;
use function array_slice;
use function array_splice;
use function count;
use function in_array;
use function is_array;
use function is_int;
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

	/**
	 * How the scope decides a condition: its boolean value, whether its left side is set and not null (`??`), whether
	 * the subject is identical to it (a match arm) or equal (a switch case).
	 */
	public const CONDITION_BOOLEAN = 'boolean';

	public const CONDITION_COALESCE = 'coalesce';

	public const CONDITION_MATCH = 'match';

	public const CONDITION_SWITCH = 'switch';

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

	/** @var list<Call> */
	private array $calls = [];

	private string $namespace = '';

	/** @var ClassMethod|Function_|Closure|ArrowFunction|PropertyHook */
	private $body;

	/** @var list<list<int>> the effects each block of the flow runs, in order */
	private array $blocks = [[], [], []];

	/** @var list<list<int>> */
	private array $successors = [[], [], []];

	/** @var array<int, int> block => the handler an exception thrown at its position goes to, of a block holding one */
	private array $throws = [];

	/** @var array<int, int> block => the handler an exception thrown at one of its positions would go to, in a try */
	private array $handlers = [];

	private int $quiet = 0;

	private int $current = ControlFlow::ENTRY;

	/** @var array<int, int> node => position before it runs */
	private array $entries = [];

	/** @var array<int, int> node => position after it ran */
	private array $exits = [];

	/** @var array<int, list<int>> effect => positions it happens at */
	private array $happens = [];

	/** @var array<int, true> effects certain on the branch the flow puts them on */
	private array $definite = [];

	/** @var list<Node> the calls, includes and evals, in the order they run */
	private array $operations = [];

	/** @var list<int> how many effects precede each operation */
	private array $operationOrder = [];

	/** @var array<int, array{CallLike, int}> effect => the call and the position of the argument it is of */
	private array $arguments = [];

	/**
	 * @var array<int, array{Node, string, list<array{int, int, bool}>, Node|null}> condition => the condition, how the
	 *     scope decides it (CONDITION_*), the edges each outcome takes (from, to, outcome), the subject it is compared to
	 */
	private array $conditions = [];

	/**
	 * @var array<int, array{Node, int, int, int, int, int, int}> the node deciding a loop's first iteration (a while or
	 *     for statement, a foreach's iterated expression) => it, the block before the loop, the loop's head blocks (from,
	 *     to before), the block the condition ends in, the block after the loop, the body's first block
	 */
	private array $loopRegions = [];

	private int $hold = 0;

	/** @var list<int> */
	private array $held = [];

	/**
	 * @var list<array{
	 *     phase: string,
	 *     region: int,
	 *     catches: list<array{int, list<string>}>,
	 *     finally: int|null,
	 *     handler: int,
	 *     catchHandler: int|null,
	 *     continuations: list<array{string, string|null, array{int, int, int}|null}>
	 * }>
	 */
	private array $tries = [];

	/**
	 * @var list<array{list<array{int, list<string>}>, int|null, int|null, array{int, string}|null}> each try statement:
	 *     its catches (entry block, the classes), its finally's entry and end blocks, the try and phase it is in
	 */
	private array $tryRegions = [];

	/** @var array<int, array{int, string}> operation => the innermost try statement around it and its phase */
	private array $operationTries = [];

	/** @var list<array{int, int, int}> break target, continue target, the tries around the loop */
	private array $loops = [];

	/** @var list<array{string, Node, int, int}> kind, node, caught, position */
	private array $stops = [];

	/** @var list<list<int>> blocks leaving a nullsafe chain early, per chain being walked */
	private array $chains = [];

	private bool $chainVar = false;

	private bool $open = false;

	/** @var list<array{Stmt, int|null, Node, string, int}> statement, the statement around it, the list's owner, name, index */
	private array $statements = [];

	/** @var list<int> */
	private array $statementStack = [];

	/** @var array<int, int> node => the innermost statement holding it */
	private array $statementOf = [];

	/** @var array<int, array<int, array{Node, string, int}>> owner => statement => the list holding it */
	private array $listsOf = [];

	private static int $visits = 0;

	private ?int $phpVersionId;

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction|PropertyHook $body
	 */
	private function __construct($body, ?int $phpVersionId)
	{
		$this->body = $body;
		$this->phpVersionId = $phpVersionId;
	}

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction|PropertyHook $node
	 */
	public static function build($node, ?int $phpVersionId): VariableEffects
	{
		$builder = new self($node, $phpVersionId);
		$builder->point($node);
		$builder->parameterClosures();
		foreach ($node->params as $param) {
			$builder->entries[spl_object_id($param)] = $builder->at();
			$builder->note($param);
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

			$builder->exits[spl_object_id($param)] = $builder->at();
		}

		if ($node instanceof PropertyHook && $node->params === [] && $node->name->toLowerString() === 'set') {
			$builder->emit(
				VariableEffect::WRITE,
				'value',
				null,
				$node,
				Tier::CERTAIN,
				new Reason(Reason::PARAMETER, 'implicit'),
			);
		}

		if ($node instanceof Closure) {
			foreach ($node->uses as $use) {
				$builder->note($use);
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

		if ($node instanceof PropertyHook) {
			$builder->hook($node);
		} elseif ($node instanceof ArrowFunction) {
			$entry = count($builder->effects);
			$builder->follow();
			$builder->walk($node->expr);
			$builder->stop(StoppingPoint::RETURN, $node->expr, Tier::NEVER);
			$builder->edge($builder->current, ControlFlow::EXIT);
			$builder->current = $builder->block();
			$builder->arrowCaptures($entry);
		} else {
			foreach ($node->stmts ?? [] as $stmt) {
				$builder->walk($stmt);
			}

			$builder->stop(StoppingPoint::END, $node, Tier::NEVER);
			$builder->edge($builder->current, ControlFlow::EXIT);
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
			$builder->calls,
			[
				'blocks' => $builder->blocks,
				'successors' => $builder->successors,
				'throws' => $builder->throws,
				'entries' => $builder->entries,
				'exits' => $builder->exits,
				'happens' => $builder->happens,
				'definite' => $builder->definite,
				'stops' => $builder->stops,
				'operations' => $builder->operations,
				'operationOrder' => $builder->operationOrder,
				'arguments' => $builder->arguments,
				'conditions' => $builder->conditions,
				'loops' => $builder->loopRegions,
				'tryRegions' => $builder->tryRegions,
				'operationTries' => $builder->operationTries,
				'open' => $builder->open,
			],
			['statements' => $builder->statements, 'statementOf' => $builder->statementOf],
		);
	}

	public static function visits(): int
	{
		return self::$visits;
	}

	/**
	 * A short `get => e` returns e; a short `set => e` stores e into the property it hooks, a store no local takes part
	 * in; an abstract hook has no body.
	 */
	private function hook(PropertyHook $hook): void
	{
		if (is_array($hook->body)) {
			foreach ($hook->body as $stmt) {
				$this->walk($stmt);
			}
		} elseif ($hook->body !== null) {
			$this->walk($hook->body);
			if ($hook->name->toLowerString() === 'get') {
				$this->stop(StoppingPoint::RETURN, $hook->body, Tier::NEVER);
				$this->edge($this->current, ControlFlow::EXIT);
				$this->current = $this->block();

				return;
			}
		}

		$this->stop(StoppingPoint::END, $hook, Tier::NEVER);
		$this->edge($this->current, ControlFlow::EXIT);
	}

	/** An arrow function binds by value, at its entry, every variable its body names but its parameters and `$this`. */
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
		$shift = count($captures);
		if ($shift === 0) {
			return;
		}

		foreach ($this->blocks as $block => $steps) {
			$this->blocks[$block] = array_map(
				static fn (int $index): int => $index >= $entry ? $index + $shift : $index,
				$steps,
			);
		}

		$happens = [];
		foreach ($this->happens as $index => $positions) {
			$happens[$index >= $entry ? $index + $shift : $index] = $positions;
		}

		$definite = [];
		foreach ($this->definite as $index => $_) {
			$definite[$index >= $entry ? $index + $shift : $index] = true;
		}

		$arguments = [];
		foreach ($this->arguments as $index => $argument) {
			$arguments[$index >= $entry ? $index + $shift : $index] = $argument;
		}

		$this->arguments = $arguments;

		$this->happens = $happens;
		$this->definite = $definite;
		$this->operationOrder = array_map(
			static fn (int $order): int => $order >= $entry ? $order + $shift : $order,
			$this->operationOrder,
		);
		$current = $this->current;
		$this->current = ControlFlow::ENTRY;
		for ($index = $entry; $index < $entry + $shift; $index++) {
			$this->step($index);
		}

		$this->current = $current;
	}

	private function walk(Node $node): void
	{
		self::$visits++;
		if ($node->hasAttribute('comments')) {
			$this->annotate($node);
		}

		$id = spl_object_id($node);
		$this->entries[$id] = $this->at();
		if ($node instanceof Stmt) {
			$from = count($this->effects);
			$closures = count($this->closures);
			$this->enterStatement($node);
			$quiet = self::cannotThrow($node);
			$this->quiet += (int) $quiet;
			$this->statement($node);
			$this->quiet -= (int) $quiet;
			array_pop($this->statementStack);
			$this->ranges[$id] = [$from, count($this->effects), $closures, count($this->closures)];
		} elseif ($node instanceof Expr) {
			if ($this->statementStack !== []) {
				$this->statementOf[$id] = $this->statementStack[count($this->statementStack) - 1];
			}

			$this->expression($node);
		} else {
			$this->children($node);
		}

		$this->exits[$id] = $this->at();
	}

	/**
	 * A statement of the body: the list holding it (of the statement around it, or of a part of that statement: an
	 * elseif, else, case, catch or finally; of the body for the outermost) and its index there.
	 */
	private function enterStatement(Stmt $stmt): void
	{
		$parent = $this->statementStack === [] ? null : $this->statementStack[count($this->statementStack) - 1];
		$owner = $parent === null ? $this->body : $this->statements[$parent][0];
		$ownerId = spl_object_id($owner);
		if (!isset($this->listsOf[$ownerId])) {
			$lists = [];
			$parts = [$owner];
			foreach ($owner->getSubNodeNames() as $name) {
				// @phpstan-ignore property.dynamicName
				$sub = $owner->$name;
				foreach (is_array($sub) ? $sub : [$sub] as $item) {
					if (
						$item instanceof ElseIf_
						|| $item instanceof Else_
						|| $item instanceof Case_
						|| $item instanceof Catch_
						|| $item instanceof Finally_
					) {
						$parts[] = $item;
					}
				}
			}

			foreach ($parts as $part) {
				foreach ($part->getSubNodeNames() as $name) {
					// @phpstan-ignore property.dynamicName
					$sub = $part->$name;
					if (!is_array($sub)) {
						continue;
					}

					foreach ($sub as $index => $item) {
						if ($item instanceof Stmt && is_int($index)) {
							$lists[spl_object_id($item)] ??= [$part, $name, $index];
						}
					}
				}
			}

			$this->listsOf[$ownerId] = $lists;
		}

		[$listOwner, $list, $index] = $this->listsOf[$ownerId][spl_object_id($stmt)] ?? [$owner, '', -1];
		$this->statements[] = [$stmt, $parent, $listOwner, $list, $index];
		$this->statementStack[] = count($this->statements) - 1;
		$this->statementOf[spl_object_id($stmt)] = count($this->statements) - 1;
	}

	/**
	 * Walks a part of a statement the flow puts somewhere of its own (a branch, a case, a catch), as walk() would.
	 *
	 * @param array<Node> $nodes
	 */
	private function part(Node $node, array $nodes, ?Expr $first = null): void
	{
		$id = spl_object_id($node);
		$from = count($this->effects);
		$closures = count($this->closures);
		$this->entries[$id] = $this->at();
		$this->note($node);
		if ($first !== null) {
			$this->walk($first);
		}

		foreach ($nodes as $inner) {
			$this->walk($inner);
		}

		$this->exits[$id] = $this->at();
		if ($node instanceof Stmt) {
			$this->ranges[$id] = [$from, count($this->effects), $closures, count($this->closures)];
		}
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
			$this->constantClosures($stmt->attrGroups, null, Declaration::IN_ATTRIBUTE);
			$this->declarations[] = new Declaration(Declaration::FUNCTION, $stmt, null, false, $this->phpVersionId);

			return;
		}

		if ($stmt instanceof ClassLike) {
			$this->declareMethods($stmt);

			return;
		}

		if ($stmt instanceof Foreach_) {
			$this->walk($stmt->expr);
			$pre = $this->current;
			$head = $this->follow();
			$after = $this->block();
			$this->current = $this->branch($head);
			$this->loopRegions[spl_object_id(
				$stmt->expr,
			)] = [$stmt->expr, $pre, $head, $after, $head, $after, $this->current];
			$this->edge($head, $after);
			$this->loops[] = [$after, $head, count($this->tries)];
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

			array_pop($this->loops);
			$this->edge($this->current, $head);
			$this->current = $after;

			return;
		}

		if ($stmt instanceof For_) {
			foreach ($stmt->init as $inner) {
				$this->walk($inner);
			}

			$pre = $this->current;
			$head = $this->follow();
			foreach ($stmt->cond as $inner) {
				$this->walk($inner);
			}

			$after = $this->block();
			$next = $this->block();
			$exit = $this->current;
			if ($stmt->cond !== []) {
				$this->edge($exit, $after);
			}

			$this->current = $this->branch($exit);
			if ($stmt->cond !== []) {
				$last = $stmt->cond[count($stmt->cond) - 1];
				$this->label($last, self::CONDITION_BOOLEAN, $exit, $after, false);
				$this->label($last, self::CONDITION_BOOLEAN, $exit, $this->current, true);
				$this->loopRegions[spl_object_id($stmt)] = [$stmt, $pre, $head, $after, $exit, $after, $this->current];
			}

			$this->loops[] = [$after, $next, count($this->tries)];
			foreach ($stmt->stmts as $inner) {
				$this->walk($inner);
			}

			array_pop($this->loops);
			$this->edge($this->current, $next);
			$this->current = $next;
			foreach ($stmt->loop as $inner) {
				$this->walk($inner);
			}

			$this->edge($this->current, $head);
			$this->current = $after;

			return;
		}

		if ($stmt instanceof While_) {
			$pre = $this->current;
			$head = $this->follow();
			$this->walk($stmt->cond);
			$after = $this->block();
			$exit = $this->current;
			$this->edge($exit, $after);
			$this->current = $this->branch($exit);
			$this->label($stmt->cond, self::CONDITION_BOOLEAN, $exit, $after, false);
			$this->label($stmt->cond, self::CONDITION_BOOLEAN, $exit, $this->current, true);
			$this->loopRegions[spl_object_id($stmt)] = [$stmt, $pre, $head, $after, $exit, $after, $this->current];
			$this->loops[] = [$after, $head, count($this->tries)];
			foreach ($stmt->stmts as $inner) {
				$this->walk($inner);
			}

			array_pop($this->loops);
			$this->edge($this->current, $head);
			$this->current = $after;

			return;
		}

		if ($stmt instanceof Do_) {
			$body = $this->follow();
			$condition = $this->block();
			$after = $this->block();
			$this->loops[] = [$after, $condition, count($this->tries)];
			foreach ($stmt->stmts as $inner) {
				$this->walk($inner);
			}

			array_pop($this->loops);
			$this->edge($this->current, $condition);
			$this->current = $condition;
			$this->walk($stmt->cond);
			$this->edge($this->current, $body);
			$this->edge($this->current, $after);
			$this->label($stmt->cond, self::CONDITION_BOOLEAN, $this->current, $body, true);
			$this->label($stmt->cond, self::CONDITION_BOOLEAN, $this->current, $after, false);
			$this->current = $after;

			return;
		}

		if ($stmt instanceof If_) {
			$this->walk($stmt->cond);
			$ends = [];
			$condition = $stmt->cond;
			$this->current = $this->branch($otherwise = $this->current);
			$this->label($condition, self::CONDITION_BOOLEAN, $otherwise, $this->current, true);
			foreach ($stmt->stmts as $inner) {
				$this->walk($inner);
			}

			$ends[] = $this->current;
			foreach ($stmt->elseifs as $elseIf) {
				$this->current = $this->branch($otherwise);
				$this->label($condition, self::CONDITION_BOOLEAN, $otherwise, $this->current, false);
				$id = spl_object_id($elseIf);
				$from = count($this->effects);
				$closures = count($this->closures);
				$this->entries[$id] = $this->at();
				$this->note($elseIf);
				$this->walk($elseIf->cond);
				$condition = $elseIf->cond;
				$this->current = $this->branch($otherwise = $this->current);
				$this->label($condition, self::CONDITION_BOOLEAN, $otherwise, $this->current, true);
				foreach ($elseIf->stmts as $inner) {
					$this->walk($inner);
				}

				$this->exits[$id] = $this->at();
				$this->ranges[$id] = [$from, count($this->effects), $closures, count($this->closures)];
				$ends[] = $this->current;
			}

			if ($stmt->else !== null) {
				$this->current = $this->branch($otherwise);
				$this->label($condition, self::CONDITION_BOOLEAN, $otherwise, $this->current, false);
				$this->part($stmt->else, $stmt->else->stmts);
				$ends[] = $this->current;
				$this->join($ends);
			} else {
				$ends[] = $otherwise;
				$this->join($ends);
				$this->label($condition, self::CONDITION_BOOLEAN, $otherwise, $this->current, false);
			}

			return;
		}

		if ($stmt instanceof Switch_) {
			$this->switch($stmt);

			return;
		}

		if ($stmt instanceof TryCatch) {
			$this->tryCatch($stmt);

			return;
		}

		if ($stmt instanceof Return_) {
			if ($stmt->expr !== null) {
				$this->walk($stmt->expr);
			}

			$this->stop(StoppingPoint::RETURN, $stmt, Tier::NEVER);
			$this->leave('return', count($this->tries) - 1);
			$this->current = $this->block();

			return;
		}

		if ($stmt instanceof Break_ || $stmt instanceof Continue_) {
			$levels = $stmt->num instanceof Int_ ? $stmt->num->value : 1;
			$loop = $this->loops[count($this->loops) - $levels] ?? null;
			if ($loop === null) {
				$this->edge($this->current, ControlFlow::EXIT);
			} else {
				$this->leave($stmt instanceof Break_ ? 'break' : 'continue', count($this->tries) - 1, $loop);
			}

			$this->current = $this->block();

			return;
		}

		if ($stmt instanceof Goto_ || $stmt instanceof Label) {
			$this->open = true;
			if ($stmt instanceof Goto_) {
				$this->current = $this->block();
			}

			return;
		}

		if ($stmt instanceof Global_) {
			foreach ($stmt->vars as $var) {
				if (!$var instanceof Variable) {
					$this->walk($var);

					continue;
				}

				$this->note($var);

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
				$this->note($var);
				$this->note($var->var);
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

		if ($stmt instanceof Namespace_) {
			$namespace = $this->namespace;
			$this->namespace = $stmt->name !== null ? $stmt->name->toString() : '';
			$this->children($stmt);
			$this->namespace = $namespace;

			return;
		}

		if ($stmt instanceof Unset_) {
			foreach ($stmt->vars as $var) {
				$mark = count($this->held);
				$root = $this->place($var);
				$this->release($mark);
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
		$continuing = $this->chainVar;
		$this->chainVar = false;
		$outermost = !$continuing && self::isChain($expr);
		if ($outermost) {
			$this->chains[] = [];
		}

		$this->expressionOf($expr);
		if ($outermost) {
			$skips = array_pop($this->chains);
			if ($skips !== []) {
				$skips[] = $this->current;
				$this->join($skips);
			}
		}
	}

	private static function isChain(Expr $expr): bool
	{
		return $expr instanceof PropertyFetch
			|| $expr instanceof NullsafePropertyFetch
			|| $expr instanceof ArrayDimFetch
			|| $expr instanceof MethodCall
			|| $expr instanceof NullsafeMethodCall
			|| $expr instanceof StaticCall
			|| $expr instanceof StaticPropertyFetch
			|| $expr instanceof FuncCall;
	}

	/** A nullsafe operator on null skips the rest of its chain. */
	private function skip(): void
	{
		$this->chains[count($this->chains) - 1][] = $this->current;
		$this->follow();
	}

	private function expressionOf(Expr $expr): void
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

			$mark = count($this->held);
			$root = $this->place($expr->var);
			$this->walk($expr->expr);
			$this->release($mark);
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
			$mark = count($this->held);
			$root = $this->place($expr->var);
			if ($expr instanceof AssignOp\Coalesce) {
				$this->release($mark);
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

				$skipped = $this->current;
				$this->current = $this->branch($skipped);
				$this->walk($expr->expr);
				$from = count($this->effects);
				$this->written($expr->var, $root, VariableEffect::WRITE, $reason, $expr, Tier::POSSIBLE, $expr->expr);
				for ($index = $from; $index < count($this->effects); $index++) {
					$this->definite[$index] = true;
				}

				$this->join([$skipped, $this->current]);

				return;
			}

			$this->walk($expr->expr);
			$this->release($mark);
			$this->written($expr->var, $root, VariableEffect::UPDATE, $reason, $expr, Tier::CERTAIN, $expr->expr);

			return;
		}

		if ($expr instanceof AssignRef) {
			$mark = count($this->held);
			$root = $this->place($expr->var);
			$this->reference($expr->expr, $expr, 'assign');
			$this->release($mark);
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
			$mark = count($this->held);
			$root = $this->place($expr->var);
			$this->release($mark);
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
			$this->optional($expr->right, $expr->left, self::CONDITION_COALESCE, false);

			return;
		}

		if (
			$expr instanceof BooleanAnd
			|| $expr instanceof BooleanOr
			|| $expr instanceof LogicalAnd
			|| $expr instanceof LogicalOr
		) {
			$this->walk($expr->left);
			$this->optional(
				$expr->right,
				$expr->left,
				self::CONDITION_BOOLEAN,
				$expr instanceof BooleanAnd || $expr instanceof LogicalAnd,
			);

			return;
		}

		if (
			$expr instanceof BinaryOp
			&& !$expr instanceof Pipe
			&& $expr->left instanceof Variable
			&& is_string($expr->left->name)
		) {
			$mark = count($this->held);
			$this->hold++;
			$this->walk($expr->left);
			$this->hold--;
			$this->walk($expr->right);
			$this->release($mark);

			return;
		}

		if ($expr instanceof Ternary) {
			$this->walk($expr->cond);
			$from = $this->current;
			$ends = [$from];
			if ($expr->if !== null) {
				$this->current = $this->branch($from);
				$this->label($expr->cond, self::CONDITION_BOOLEAN, $from, $this->current, true);
				$this->walk($expr->if);
				$ends = [$this->current];
			}

			$this->current = $this->branch($from);
			$this->label($expr->cond, self::CONDITION_BOOLEAN, $from, $this->current, false);
			$this->walk($expr->else);
			$ends[] = $this->current;
			$this->join($ends);
			if ($expr->if === null) {
				$this->label($expr->cond, self::CONDITION_BOOLEAN, $from, $this->current, true);
			}

			return;
		}

		if ($expr instanceof Match_) {
			$this->match($expr);

			return;
		}

		if ($expr instanceof Throw_) {
			$this->walk($expr->expr);
			$thrown = $expr->expr;
			$this->throwing(
				$expr,
				$thrown instanceof New_ && $thrown->class instanceof Name ? self::className($thrown->class) : null,
			);

			return;
		}

		if ($expr instanceof Exit_) {
			if ($expr->expr !== null) {
				$this->walk($expr->expr);
			}

			$this->stop(StoppingPoint::EXIT, $expr, Tier::NEVER);
			$this->edge($this->current, ControlFlow::EXIT);
			$this->current = $this->block();

			return;
		}

		if ($expr instanceof Closure) {
			$this->constantClosures($expr->attrGroups, null, Declaration::IN_ATTRIBUTE);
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
			$this->constantClosures($expr->attrGroups, null, Declaration::IN_ATTRIBUTE);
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
			&& $expr->name instanceof Name
			&& $expr->name->getLast() !== ''
			&& strtolower($expr->name->getLast()) === 'assert'
			&& !$expr->isFirstClassCallable()
		) {
			// Assertions compiled out (zend.assertions -1) evaluate nothing.
			$skipped = $this->current;
			$this->current = $this->branch($skipped);
			$this->call($expr);
			$this->join([$skipped, $this->current]);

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
			$this->operation($expr);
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

		if ($expr instanceof Clone_) {
			// A position of its own, where a consumer may state that the clone terminates; no implicit throw.
			$this->walk($expr->expr);
			$this->operation($expr, false);

			return;
		}

		if ($expr instanceof Eval_) {
			$this->walk($expr->expr);
			$this->operation($expr);
			$this->emit(VariableEffect::MAY_WRITE, null, null, $expr, Tier::POSSIBLE, new Reason(Reason::EVAL));

			return;
		}

		if ($expr instanceof Array_) {
			foreach ($expr->items as $item) {
				$id = spl_object_id($item);
				$this->entries[$id] = $this->at();
				$this->note($item);
				if ($item->key !== null) {
					$this->walk($item->key);
				}

				if ($item->byRef) {
					$this->reference($item->value, $expr, 'arrayItem');
				} else {
					$this->walk($item->value);
				}

				$this->exits[$id] = $this->at();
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
				$this->chainVar = true;
				$this->walk($call->name);
			} else {
				$cloneWith = $call->name->toLowerString() === 'clone' && !$call->isFirstClassCallable();
			}
		} elseif ($call instanceof MethodCall || $call instanceof NullsafeMethodCall) {
			$kind = $call instanceof MethodCall ? 'method' : 'nullsafeMethod';
			$this->chainVar = true;
			$this->walk($call->var);
			if ($call instanceof NullsafeMethodCall) {
				$this->skip();
			}

			if ($call->name instanceof Expr) {
				$this->walk($call->name);
			}
		} elseif ($call instanceof StaticCall) {
			$kind = 'static';
			if ($call->class instanceof Expr) {
				$this->chainVar = true;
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

			$position = count($args);
			$args[] = $arg;
			$id = spl_object_id($arg);
			$this->entries[$id] = $this->at();
			$this->note($arg);
			if ($arg->name !== null) {
				$this->walk($arg->name);
			}

			if ($arg->value instanceof Variable) {
				$this->note($arg->value);
				if (!is_string($arg->value->name)) {
					$this->walk($arg->value->name);
				}

				$this->arguments[$this->emit(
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
				)] = [$call, $position];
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

			$this->exits[$id] = $this->at();
		}

		$this->operation($call);
		$this->calls[] = $this->describe($call, $kind, $args);
		foreach ($args as $position => $arg) {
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
					$this->arguments[$this->emit(
						VariableEffect::STORE,
						null,
						null,
						$call,
						Tier::POSSIBLE,
						new Reason(Reason::BY_REFERENCE, $kind . ($arg->byRef ? '&' : '')),
						null,
						$arg->value,
					)] = [$call, $position];
				}

				continue;
			}

			$this->arguments[$this->emit(
				$root === $arg->value ? VariableEffect::MAY_WRITE : VariableEffect::WRITE_THROUGH,
				is_string($root->name) ? $root->name : null,
				$root,
				$call,
				$cloneWith ? Tier::NEVER : Tier::POSSIBLE,
				new Reason(Reason::BY_REFERENCE, $kind . ($arg->byRef ? '&' : '')),
				null,
				$arg->value,
			)] = [$call, $position];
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

	// The flow: blocks of effects run in order, successors between them; a position is a block and how many of its
	// effects ran.

	/**
	 * A new block; inside a try, a position of it that may throw throws to the try's handler, unless it is the try's own
	 * structure.
	 */
	private function block(bool $plain = false): int
	{
		$this->blocks[] = [];
		$this->successors[] = [];
		$block = count($this->blocks) - 1;
		$handler = $plain ? null : $this->handler();
		if ($handler !== null) {
			$this->handlers[$block] = $handler;
		}

		return $block;
	}

	private function edge(int $from, int $to): void
	{
		$this->successors[$from][] = $to;
	}

	/** A new block run after the current one, made current. */
	private function follow(): int
	{
		$next = $this->block();
		$this->edge($this->current, $next);
		$this->current = $next;

		return $next;
	}

	/** A new block run after the given one, on one of its branches. */
	private function branch(int $from): int
	{
		$next = $this->block();
		$this->edge($from, $next);

		return $next;
	}

	/**
	 * @param list<int> $ends
	 */
	private function join(array $ends): void
	{
		$this->current = $this->block();
		foreach ($ends as $end) {
			$this->edge($end, $this->current);
		}
	}

	private function at(): int
	{
		return $this->current * ControlFlow::BLOCK + count($this->blocks[$this->current]);
	}

	private function step(int $index): void
	{
		$throws = $this->throwsNext();
		$position = $this->at();
		$this->happens[$index][] = $position;
		$this->blocks[$this->current][] = $index;
		$effect = $this->effects[$index];
		$node = $effect->getPoint()->getNode();
		if (
			$node instanceof Variable
			&& ($effect->getKind() === VariableEffect::READ || $effect->getKind() === VariableEffect::GUARDED_READ)
		) {
			$this->entries[spl_object_id($node)] = $position;
			$this->exits[spl_object_id($node)] = $position + 1;
		}

		if ($throws) {
			$this->placedThrowing();
		}
	}

	/**
	 * Whether the next position may throw to a handler (a position of a statement cannotThrow() does not take, in a
	 * try): it starts a block of its own, unless the current one holds nothing yet.
	 */
	private function throwsNext(): bool
	{
		if ($this->quiet > 0 || !isset($this->handlers[$this->current])) {
			return false;
		}

		if ($this->blocks[$this->current] !== []) {
			$this->follow();
		}

		return true;
	}

	/** The position just placed may throw: its block throws to the handler, and the next position starts a block. */
	private function placedThrowing(): void
	{
		$this->throws[$this->current] = $this->handlers[$this->current];
		$this->follow();
	}

	/**
	 * An operation without an effect of its own (a call, an include, an eval, which may throw: a position of its own
	 * inside a try; a clone, which does not), where an effect a consumer assumes for it happens (ControlFlow::OPERATION -
	 * its index).
	 */
	private function operation(Node $node, bool $throws = true): void
	{
		$try = $this->innermostTry();
		if ($try !== null) {
			$this->operationTries[count($this->operations)] = $try;
		}

		$throws = $throws && $this->throwsNext();
		$this->operations[] = $node;
		$this->operationOrder[] = count($this->effects);
		$this->blocks[$this->current][] = ControlFlow::OPERATION - count($this->operations) + 1;
		if ($throws) {
			$this->placedThrowing();
		}
	}

	/**
	 * @return array{int, string}|null
	 */
	private function innermostTry(): ?array
	{
		$try = $this->tries[count($this->tries) - 1] ?? null;

		return $try !== null ? [$try['region'], $try['phase']] : null;
	}

	/** Runs the effects held since the mark, where PHP runs them: an operand variable is read by the operation using it. */
	private function release(int $mark): void
	{
		$held = array_slice($this->held, $mark);
		$this->held = array_slice($this->held, 0, $mark);
		foreach ($held as $index) {
			$this->step($index);
		}
	}

	/**
	 * Where an exception thrown by the current position goes when a try of the body is around it: any position of a
	 * statement may throw (a call, a conversion, an undefined offset with a handler), but one no operand makes throw.
	 */
	private function handler(): ?int
	{
		for ($index = count($this->tries) - 1; $index >= 0; $index--) {
			$try = $this->tries[$index];
			if ($try['phase'] === 'try') {
				return $try['handler'];
			}

			if ($try['phase'] === 'catch' && $try['catchHandler'] !== null) {
				return $try['catchHandler'];
			}
		}

		return null;
	}

	private function stop(string $kind, Node $node, int $caught): void
	{
		$this->stops[] = [$kind, $node, $caught, $this->at()];
	}

	/**
	 * Leaves the current position by a return, a break or continue (to the loop), an exception of a class (null:
	 * unknown) or an implicit one, through the finally blocks of the tries from $from outwards.
	 *
	 * @param array{int, int, int}|null $loop
	 */
	private function leave(string $how, int $from, ?array $loop = null, ?string $class = null): void
	{
		$this->leaveFrom($this->current, $how, $from, $loop, $class);
	}

	/**
	 * @param array{int, int, int}|null $loop
	 */
	private function leaveFrom(int $block, string $how, int $from, ?array $loop, ?string $class): void
	{
		$throws = $how === 'throw' || $how === 'implicit';
		for ($index = $from; $index >= ($loop !== null ? $loop[2] : 0); $index--) {
			$try = $this->tries[$index];
			if ($try['phase'] === 'finally') {
				continue;
			}

			if ($try['phase'] === 'try' && $throws) {
				if ($how === 'implicit') {
					$this->edge($block, $try['handler']);

					return;
				}

				foreach ($try['catches'] as [$entry, $types]) {
					$caught = self::catches($types, $class);
					if ($caught !== Tier::NEVER) {
						$this->edge($block, $entry);
					}

					if ($caught === Tier::CERTAIN) {
						return;
					}
				}
			}

			if ($try['finally'] !== null) {
				if ($how === 'implicit' && $try['phase'] === 'catch' && $try['catchHandler'] !== null) {
					$this->edge($block, $try['catchHandler']);

					return;
				}

				$this->edge($block, $try['finally']);
				$this->addContinuation($index, [$how, $class, $loop]);

				return;
			}
		}

		if ($loop !== null) {
			$this->edge($block, $how === 'break' ? $loop[0] : $loop[1]);
		} elseif ($how === 'implicit') {
			$this->edge($block, ControlFlow::IMPLICIT_EXIT);
		} else {
			$this->edge($block, ControlFlow::EXIT);
		}
	}

	/**
	 * Whether a catch of the types takes an exception of the class (null: unknown): by its name only, or as Throwable.
	 *
	 * @param list<string> $types
	 */
	private static function catches(array $types, ?string $class): int
	{
		foreach ($types as $type) {
			if ($type === 'throwable' || ($class !== null && $type === $class)) {
				return Tier::CERTAIN;
			}
		}

		return Tier::POSSIBLE;
	}

	/**
	 * A statement no operand makes throw (no call, conversion, offset, property, constant or class lookup, no read of a
	 * variable that may be undefined, whose warning an error handler may throw): a plain variable assigned or `??=` a
	 * literal, `true`/`false`/`null`, `X::class` or an array of these, bound by reference to another; unset() and
	 * `global` of plain variables, `static` ones with such defaults; an empty statement. What PHPStan gives no throw
	 * point either.
	 */
	public static function cannotThrow(Stmt $stmt): bool
	{
		if ($stmt instanceof Nop) {
			return true;
		}

		if ($stmt instanceof Unset_ || $stmt instanceof Global_) {
			foreach ($stmt->vars as $var) {
				if (!self::isPlainVariable($var)) {
					return false;
				}
			}

			return true;
		}

		if ($stmt instanceof Static_) {
			foreach ($stmt->vars as $var) {
				if (
					!self::isPlainVariable($var->var)
					|| (
						$var->default !== null
						&& !self::isPlainValue($var->default)
					)
				) {
					return false;
				}
			}

			return true;
		}

		if (!$stmt instanceof Expression) {
			return false;
		}

		$expr = $stmt->expr;
		if ($expr instanceof AssignRef) {
			return self::isPlainVariable($expr->var) && self::isPlainVariable($expr->expr);
		}

		return ($expr instanceof Assign || $expr instanceof AssignOp\Coalesce)
			&& self::isPlainVariable($expr->var)
			&& self::isPlainValue($expr->expr);
	}

	private static function isPlainVariable(Expr $expr): bool
	{
		return $expr instanceof Variable && is_string($expr->name) && $expr->name !== 'this';
	}

	private static function isPlainValue(Expr $expr): bool
	{
		if ($expr instanceof UnaryMinus || $expr instanceof UnaryPlus) {
			$expr = $expr->expr;

			return $expr instanceof Int_ || $expr instanceof Float_;
		}

		if (
			$expr instanceof Int_
			|| $expr instanceof Float_
			|| $expr instanceof String_
		) {
			return true;
		}

		if ($expr instanceof ConstFetch) {
			return in_array($expr->name->toLowerString(), ['true', 'false', 'null'], true);
		}

		if ($expr instanceof ClassConstFetch) {
			return $expr->class instanceof Name
				&& !$expr->class->isSpecialClassName()
				&& $expr->name instanceof Identifier
				&& $expr->name->toLowerString() === 'class';
		}

		if (!$expr instanceof Array_) {
			return false;
		}

		foreach ($expr->items as $item) {
			if (
				$item->unpack
				|| ($item->key !== null && !$item->key instanceof Int_ && !$item->key instanceof String_)
				|| !self::isPlainValue($item->value)
			) {
				return false;
			}
		}

		return true;
	}

	private static function className(Name $name): string
	{
		$resolved = $name->getAttribute('resolvedName');

		return strtolower(ltrim($resolved instanceof Name ? $resolved->toString() : $name->toString(), '\\'));
	}

	/** How surely a throw at the current position is caught inside the body. */
	private function caught(?string $class): int
	{
		$caught = Tier::NEVER;
		for ($index = count($this->tries) - 1; $index >= 0; $index--) {
			$try = $this->tries[$index];
			if ($try['phase'] !== 'try') {
				continue;
			}

			foreach ($try['catches'] as [, $types]) {
				$tier = self::catches($types, $class);
				if ($tier === Tier::CERTAIN) {
					return Tier::CERTAIN;
				}

				$caught = Tier::POSSIBLE;
			}
		}

		return $caught;
	}

	private function throwing(Node $node, ?string $class): void
	{
		$this->stop(StoppingPoint::THROW, $node, $this->caught($class));
		$this->leave('throw', count($this->tries) - 1, null, $class);
		$this->current = $this->block();
	}

	private function tryCatch(TryCatch $stmt): void
	{
		$index = count($this->tries);
		$finally = $stmt->finally !== null ? $this->block(true) : null;
		$handler = $this->block(true);
		$catches = [];
		foreach ($stmt->catches as $catch) {
			$types = [];
			foreach ($catch->types as $type) {
				$types[] = self::className($type);
			}

			$catches[] = [$this->block(true), $types];
		}

		$after = $this->block(true);
		$catchHandler = $finally !== null ? $this->block(true) : null;
		$region = count($this->tryRegions);
		$this->tryRegions[] = [$catches, $finally, null, $this->innermostTry()];
		$this->tries[] = [
			'phase' => 'try',
			'region' => $region,
			'catches' => $catches,
			'finally' => $finally,
			'handler' => $handler,
			'catchHandler' => $catchHandler,
			'continuations' => [],
		];
		foreach ($catches as [$entry]) {
			$this->edge($handler, $entry);
		}

		if ($finally !== null) {
			$this->edge($handler, $finally);
			$this->addContinuation($index, ['implicit', null, null]);
			$this->edge($catchHandler, $finally);
		} else {
			$this->leaveFrom($handler, 'implicit', $index - 1, null, null);
		}

		$this->follow();
		foreach ($stmt->stmts as $inner) {
			$this->walk($inner);
		}

		$this->leaveTry($index, $after);
		$this->enterPhase($index, 'catch');
		foreach ($stmt->catches as $position => $catch) {
			$this->current = $this->enter($catches[$position][0]);
			$id = spl_object_id($catch);
			$from = count($this->effects);
			$closures = count($this->closures);
			$this->entries[$id] = $this->at();
			$this->note($catch);
			if ($catch->var !== null) {
				$this->note($catch->var);
			}

			if ($catch->var !== null && is_string($catch->var->name)) {
				$this->emit(
					VariableEffect::WRITE,
					$catch->var->name,
					$catch->var,
					$catch,
					Tier::CERTAIN,
					new Reason(Reason::CATCH),
					null,
					$catch->var,
				);
			}

			foreach ($catch->stmts as $inner) {
				$this->walk($inner);
			}

			$this->exits[$id] = $this->at();
			$this->ranges[$id] = [$from, count($this->effects), $closures, count($this->closures)];
			$this->leaveTry($index, $after);
		}

		if ($stmt->finally !== null) {
			$this->enterPhase($index, 'finally');
			$this->current = $this->enter($finally);
			$this->part($stmt->finally, $stmt->finally->stmts);
			$end = $this->current;
			$this->tryRegions[$region][2] = $end;
			$try = $this->tries[$index];
			array_pop($this->tries);
			$done = [];
			foreach ($try['continuations'] as [$how, $class, $loop]) {
				$key = $how . ':' . ($class ?? '') . ':' . ($loop !== null ? $loop[0] . ':' . $loop[1] : '');
				if (isset($done[$key])) {
					continue;
				}

				$done[$key] = true;
				if ($how === 'normal') {
					$this->edge($end, $after);
				} else {
					$this->leaveFrom($end, $how, $index - 1, $loop, $class);
				}
			}
		} else {
			array_pop($this->tries);
		}

		$this->current = $this->enter($after);
	}

	/**
	 * @param array{string, string|null, array{int, int, int}|null} $continuation
	 */
	private function addContinuation(int $index, array $continuation): void
	{
		$try = $this->tries[$index];
		$try['continuations'][] = $continuation;
		$this->tries[$index] = $try;
	}

	private function enterPhase(int $index, string $phase): void
	{
		$try = $this->tries[$index];
		$try['phase'] = $phase;
		$this->tries[$index] = $try;
	}

	/** A block of a try's structure, entered: a position of it that may throw throws to the handler around it now. */
	private function enter(int $block): int
	{
		$handler = $this->handler();
		if ($handler !== null) {
			$this->handlers[$block] = $handler;
		}

		return $block;
	}

	private function leaveTry(int $index, int $after): void
	{
		if ($this->tries[$index]['finally'] !== null) {
			$this->edge($this->current, $this->tries[$index]['finally']);
			$this->addContinuation($index, ['normal', null, null]);
		} else {
			$this->edge($this->current, $after);
		}
	}

	private function switch(Switch_ $stmt): void
	{
		$subject = $this->subject($stmt->cond);
		$after = $this->block();
		$this->loops[] = [$after, $after, count($this->tries)];
		$compare = $this->current;
		$bodies = [];
		$ends = [];
		$default = null;
		foreach ($stmt->cases as $position => $case) {
			$bodies[$position] = $this->block();
			$id = spl_object_id($case);
			$from = count($this->effects);
			$closures = count($this->closures);
			$this->current = $compare;
			$this->entries[$id] = $this->at();
			$this->note($case);
			if ($case->cond !== null) {
				$this->walk($case->cond);
				foreach ($subject as $index) {
					$this->step($index);
				}

				$this->edge($this->current, $bodies[$position]);
				$this->label(
					$case->cond,
					self::CONDITION_SWITCH,
					$this->current,
					$bodies[$position],
					true,
					$stmt->cond,
				);
				$compared = $this->current;
				$compare = $this->current = $this->branch($compared);
				$this->label($case->cond, self::CONDITION_SWITCH, $compared, $compare, false, $stmt->cond);
			} else {
				$default = $position;
			}

			$this->current = $bodies[$position];
			foreach ($case->stmts as $inner) {
				$this->walk($inner);
			}

			$this->exits[$id] = $this->at();
			$this->ranges[$id] = [$from, count($this->effects), $closures, count($this->closures)];
			$ends[$position] = $this->current;
		}

		$this->edge($compare, $default !== null ? $bodies[$default] : $after);
		$count = count($ends);
		for ($position = 0; $position < $count; $position++) {
			$this->edge($ends[$position], $bodies[$position + 1] ?? $after);
		}

		array_pop($this->loops);
		$this->current = $after;
	}

	/**
	 * The subject of a switch or match: a local alone is read at each comparison (PHP compares the variable itself), so
	 * its read is held for them.
	 *
	 * @return list<int>
	 */
	private function subject(Expr $subject): array
	{
		if (!$subject instanceof Variable || !is_string($subject->name)) {
			$this->walk($subject);

			return [];
		}

		$mark = count($this->held);
		$this->hold++;
		$this->walk($subject);
		$this->hold--;
		$held = array_slice($this->held, $mark);
		$this->held = array_slice($this->held, 0, $mark);

		return $held;
	}

	private function match(Match_ $match): void
	{
		$subject = $this->subject($match->cond);
		$compare = $this->current;
		$ends = [];
		$default = null;
		foreach ($match->arms as $arm) {
			$body = $this->block();
			$this->current = $compare;
			$this->note($arm);
			if ($arm->conds === null) {
				$default = $body;
			}

			foreach ($arm->conds ?? [] as $cond) {
				$this->walk($cond);
				foreach ($subject as $index) {
					$this->step($index);
				}

				$this->edge($this->current, $body);
				$this->label($cond, self::CONDITION_MATCH, $this->current, $body, true, $match->cond);
				$compared = $this->current;
				$compare = $this->current = $this->branch($compared);
				$this->label($cond, self::CONDITION_MATCH, $compared, $compare, false, $match->cond);
			}

			$this->current = $body;
			$id = spl_object_id($arm);
			$this->entries[$id] = $this->at();
			$this->walk($arm->body);
			$this->exits[$id] = $this->at();
			$ends[] = $this->current;
		}

		if ($default !== null) {
			$this->edge($compare, $default);
		} else {
			$this->current = $compare;
			$this->throwing($match, 'unhandledmatcherror');
		}

		$this->join($ends);
	}

	/**
	 * What a function reaching its caller's scope by name does there (`extract()`, `compact()`, `assert('code')`,
	 * `func_get_args()`, …), called directly or through `call_user_func()` with its arguments.
	 *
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

	/**
	 * Code given to assert() as a string is evaluated in the caller's scope below PHP 8.0 (when assertions are
	 * compiled and active); from PHP 8.0 a string is an ordinary value.
	 */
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

	/**
	 * func_get_args() reads every parameter's current value, func_get_arg(n) the n-th (any, of a computed n).
	 *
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

	/**
	 * call_user_func() and call_user_func_array() of a literal function name are compiled as a direct call when the
	 * name is resolved at compile time (zend_compile_func_cuf() and zend_compile_func_cufa() of Zend/zend_compile.c,
	 * tried only for a fully qualified call or outside a namespace), so a scope function runs in the caller's scope.
	 * Otherwise the call is dynamic, which PHP 7.1 forbids for these functions (zend_forbid_dynamic_call(): a warning
	 * before PHP 8.0, an Error since).
	 *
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
			&& (
				$call->name instanceof FullyQualified
				|| (!$call->name->hasAttribute('namespacedName') && $this->namespace === '')
			);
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

	/** A scope function whose arguments are not known reads or may write every variable. */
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

	/**
	 * The methods of a class in order, each followed by the hooks of the properties its parameters promote, and the
	 * hooks of each property.
	 *
	 * @param FuncCall|MethodCall|NullsafeMethodCall|StaticCall|New_ $call
	 * @param list<Arg> $args
	 */
	private function describe(CallLike $call, string $kind, array $args): Call
	{
		$name = null;
		$candidates = [];
		$class = null;
		if ($call instanceof FuncCall) {
			if ($call->name instanceof Name) {
				$name = $call->name->toString();
				$candidates = $this->functionCandidates($call->name);
			}
		} elseif ($call instanceof New_ || $call instanceof StaticCall) {
			if ($call->class instanceof Name) {
				$class = $this->resolvedClass($call->class);
			}

			if ($call instanceof StaticCall && $call->name instanceof Identifier) {
				$name = $call->name->toString();
			}
		} elseif ($call->name instanceof Identifier) {
			$name = $call->name->toString();
		}

		return new Call($kind, $call, $name, $candidates, $class, $args);
	}

	/**
	 * PHP-Parser's NameResolver puts the namespaced name of an unqualified function on it and resolves the others; a
	 * name it did not resolve is taken in the namespace the walk is in.
	 *
	 * @return list<string>
	 */
	private function functionCandidates(Name $name): array
	{
		if ($name instanceof FullyQualified) {
			return [$name->toString()];
		}

		$namespaced = $name->getAttribute('namespacedName');
		if ($namespaced instanceof Name) {
			return [$namespaced->toString(), $name->toString()];
		}

		$resolved = $name->getAttribute('resolvedName');
		if ($resolved instanceof Name) {
			return [ltrim($resolved->toString(), '\\')];
		}

		if ($name instanceof Relative) {
			return [ltrim($this->namespace . '\\' . $name->toString(), '\\')];
		}

		if ($this->namespace === '') {
			return [$name->toString()];
		}

		return $name->isUnqualified()
			? [$this->namespace . '\\' . $name->toString(), $name->toString()]
			: [$this->namespace . '\\' . $name->toString()];
	}

	private function resolvedClass(Name $name): string
	{
		if ($name instanceof FullyQualified || $name->isSpecialClassName()) {
			return $name->toString();
		}

		$resolved = $name->getAttribute('resolvedName');
		if ($resolved instanceof Name) {
			return ltrim($resolved->toString(), '\\');
		}

		return ltrim(
			($name instanceof Relative || $this->namespace !== '' ? $this->namespace . '\\' : '') . $name->toString(),
			'\\',
		);
	}

	private function declareMethods(ClassLike $class): void
	{
		$this->constantClosures($class->attrGroups, $class, Declaration::IN_ATTRIBUTE);
		foreach ($class->stmts as $member) {
			if ($member instanceof ClassMethod) {
				$this->constantClosures($member->attrGroups, $class, Declaration::IN_ATTRIBUTE);
				$this->declarations[] = new Declaration(
					Declaration::METHOD,
					$member,
					$class,
					false,
					$this->phpVersionId,
				);
				foreach ($member->params as $param) {
					$this->declareHooks($param->hooks, $class);
				}
			} elseif ($member instanceof Property) {
				$this->constantClosures($member->attrGroups, $class, Declaration::IN_ATTRIBUTE);
				$this->constantClosures($member->props, $class, Declaration::IN_PROPERTY);
				$this->declareHooks($member->hooks, $class);
			} elseif ($member instanceof ClassConst) {
				$this->constantClosures($member->attrGroups, $class, Declaration::IN_ATTRIBUTE);
				$this->constantClosures($member->consts, $class, Declaration::IN_CLASS_CONSTANT);
			} elseif ($member instanceof EnumCase) {
				$this->constantClosures($member->attrGroups, $class, Declaration::IN_ATTRIBUTE);
				if ($member->expr !== null) {
					$this->constantClosures([$member->expr], $class, Declaration::IN_ENUM_CASE);
				}
			}
		}
	}

	/**
	 * The closures and arrow functions of constant expressions (PHP 8.5): declarations of the body listing them, never
	 * walked as its code; a nested one is the outer one's.
	 *
	 * @param array<Node> $nodes
	 */
	private function constantClosures(array $nodes, ?ClassLike $class, string $where): void
	{
		foreach ($nodes as $node) {
			self::$visits++;
			if ($node instanceof Closure || $node instanceof ArrowFunction) {
				$this->declarations[] = new Declaration(
					$node instanceof Closure ? Declaration::CLOSURE : Declaration::ARROW_FUNCTION,
					$node,
					$class,
					false,
					$this->phpVersionId,
					$where,
				);

				continue;
			}

			foreach ($node->getSubNodeNames() as $name) {
				// @phpstan-ignore property.dynamicName
				$sub = $node->$name;
				if ($sub instanceof Node) {
					$this->constantClosures([$sub], $class, $where);
				} elseif (is_array($sub)) {
					$inner = [];
					foreach ($sub as $item) {
						if ($item instanceof Node) {
							$inner[] = $item;
						}
					}

					$this->constantClosures($inner, $class, $where);
				}
			}
		}
	}

	/** The closures of a function-like's own parameters (defaults and attributes): created when it is called. */
	private function parameterClosures(): void
	{
		foreach ($this->body instanceof PropertyHook ? $this->body->params : $this->body->getParams() as $param) {
			$this->constantClosures($param->attrGroups, null, Declaration::IN_ATTRIBUTE);
			if ($param->default !== null) {
				$this->constantClosures([$param->default], null, Declaration::IN_PARAMETER);
			}
		}
	}

	/**
	 * @param array<PropertyHook> $hooks
	 */
	private function declareHooks(array $hooks, ClassLike $class): void
	{
		foreach ($hooks as $hook) {
			$this->declarations[] = new Declaration(
				Declaration::PROPERTY_HOOK,
				$hook,
				$class,
				false,
				$this->phpVersionId,
			);
		}
	}

	/**
	 * A node the pass evaluates without walking it as a whole: a doc tag on it is annotated there, and the flow knows
	 * the position the evaluation reaches it at.
	 */
	private function note(Node $node): void
	{
		if (!$node->hasAttribute('comments')) {
			return;
		}

		$this->annotate($node);
		$id = spl_object_id($node);
		if ($this->statementStack !== []) {
			$this->statementOf[$id] ??= $this->statementStack[count($this->statementStack) - 1];
		}

		$this->entries[$id] ??= $this->at();
		$this->exits[$id] ??= $this->at();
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

	/** An operand evaluated only on some runs (the right side of `&&`, `||`, `??`): when the condition has the outcome. */
	private function optional(Expr $expr, Expr $condition, string $how, bool $outcome): void
	{
		$from = $this->current;
		$this->current = $this->branch($from);
		$this->label($condition, $how, $from, $this->current, $outcome);
		$this->walk($expr);
		$this->join([$from, $this->current]);
		$this->label($condition, $how, $from, $this->current, !$outcome);
	}

	/** An edge the condition's outcome takes (the scope tier removes the edges of an outcome it never has). */
	private function label(Node $condition, string $how, int $from, int $to, bool $outcome, ?Node $subject = null): void
	{
		$id = spl_object_id($condition);
		if (!isset($this->conditions[$id])) {
			$this->conditions[$id] = [$condition, $how, [], $subject];
		}

		$this->conditions[$id][2][] = [$from, $to, $outcome];
	}

	/** A local used directly as an operand is read by the operation, after the other operands are evaluated. */
	private function operand(Expr $expr): void
	{
		if ($expr instanceof Variable && is_string($expr->name)) {
			$this->hold++;
			$this->walk($expr);
			$this->hold--;
		} else {
			$this->walk($expr);
		}
	}

	/** A read of a local, the root of a fetch chain or alone. */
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

		$nullsafe = false;
		foreach ($chain as $link) {
			$nullsafe = $nullsafe || $link instanceof NullsafePropertyFetch;
		}

		// The fetches of a chain on a local run after its offsets and names are evaluated (PHP delays them), unless a
		// nullsafe operator has to look at what an inner one gives.
		$mark = count($this->held);
		$entry = $this->entries[spl_object_id($expr)] ?? $this->at();
		if ($base instanceof Variable) {
			self::$visits++;
			if ($base->hasAttribute('comments')) {
				$this->annotate($base);
			}

			if (!$nullsafe) {
				$this->hold++;
			}

			$this->read($base, $expr);
			if (!$nullsafe) {
				$this->hold--;
			}
		} else {
			$this->chainVar = true;
			$this->walk($base);
		}

		for ($index = count($chain) - 1; $index >= 0; $index--) {
			$link = $chain[$index];
			if ($index > 0) {
				$this->note($link);
			}

			if ($link instanceof NullsafePropertyFetch) {
				$this->skip();
			}

			$part = $link instanceof ArrayDimFetch ? $link->dim : ($link->name instanceof Expr ? $link->name : null);
			if ($part !== null) {
				if ($nullsafe) {
					$this->walk($part);
				} else {
					$this->operand($part);
				}
			}
		}

		$this->release($mark);
		foreach ($chain as $link) {
			$this->entries[spl_object_id($link)] = $entry;
			$this->exits[spl_object_id($link)] = $this->at();
		}
	}

	/** A local holding the value a place is in, when the place is the local or an offset or property of what it holds. */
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

	/** An offset, property or static property of something: a place a by-reference argument can write. */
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

		$mark = count($this->held);
		$root = $this->place($target);
		$this->release($mark);
		$this->written($target, $root, $kind, $reason, $at, Tier::CERTAIN);
	}

	private function listItems(List_ $list, Node $at): void
	{
		foreach ($list->items as $item) {
			if ($item === null) {
				continue;
			}

			$this->note($item);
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

	/**
	 * Evaluates what a written place is computed from (offsets, property names, the object a call returns) and returns
	 * the local it writes or writes through.
	 */
	private function place(Expr $target): ?Variable
	{
		$this->place++;
		if ($target instanceof Variable) {
			$this->note($target);
			if (!is_string($target->name)) {
				$this->walk($target->name);
			}

			$this->place--;

			return $target;
		}

		$root = $this->chain($target, true);
		$this->place--;

		return $root;
	}

	private function chain(Expr $expr, bool $operands = false): ?Variable
	{
		$this->note($expr);
		if ($expr instanceof Variable) {
			if (!is_string($expr->name)) {
				$this->walk($expr->name);
			}

			return $expr;
		}

		if (
			$expr instanceof ArrayDimFetch
			|| $expr instanceof PropertyFetch
			|| $expr instanceof NullsafePropertyFetch
		) {
			$id = spl_object_id($expr);
			$this->entries[$id] = $this->at();
			$root = $this->chain($expr->var, $operands);
			$part = $expr instanceof ArrayDimFetch ? $expr->dim : ($expr->name instanceof Expr ? $expr->name : null);
			if ($part !== null) {
				if ($operands) {
					$this->operand($part);
				} else {
					$this->walk($part);
				}
			}

			$this->exits[$id] = $this->at();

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
			$this->note($source);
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

	/**
	 * A write of a place in `$GLOBALS` is the same effect on the global variable its first key names (a write through
	 * it when the place is deeper).
	 */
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

	/** The `$GLOBALS[k]` a place is in. */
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
		if ($this->statementStack !== [] && !isset($this->statementOf[$id])) {
			$this->statementOf[$id] = $this->statementStack[count($this->statementStack) - 1];
		}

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
		$index = count($this->effects) - 1;
		if ($this->hold > 0) {
			$this->held[] = $index;
		} else {
			$this->step($index);
		}

		return $index;
	}

}
