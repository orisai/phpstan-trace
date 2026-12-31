<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

use OriPhpstan\Trace\Ir\CallableCreation;
use OriPhpstan\Trace\Ir\Leaf;
use OriPhpstan\Trace\Summary\SummaryBuilder;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Global_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Static_;
use PhpParser\Node\Stmt\Unset_;
use PHPStan\Reflection\ReflectionProvider;
use function array_diff_key;
use function array_key_first;
use function count;
use function is_string;
use function strncmp;
use function strrpos;
use function substr;

/**
 * The objects an expression may evaluate to on a path, read off the locals of the body and the fields the trace keeps;
 * what the core cannot read the domain answers.
 */
final class Values
{

	/**
	 * A field of a callable whose body the trace reads holding what it captures by value or the object it is bound to,
	 * and the field marking such a callable.
	 */
	public const HELD = "\0held:";

	public const READABLE = "\0readable";

	/**
	 * The marks the core keeps of an object on a path, under a heap entry no object has: whether its `new` ran once or more
	 * (ONCE, MANY), whether code the trace does not read was handed it (ESCAPED).
	 */
	public const OBJECTS = "\0objects";

	/**
	 * The variables the closures of a frame that returned share by reference (`sharing()`), under a heap entry no object
	 * has.
	 */
	private const SHARED = "\0shared";

	private const ONCE = 'once';

	private const MANY = 'many';

	private const ESCAPED = 'escaped';

	/**
	 * The names a local is one variable with (`$a = &$b`), kept as a local of its own; those it is one variable with on
	 * every path joined (PathState::MUST).
	 */
	private const REFERENCE = "\0ref:";

	private const MUST_REFERENCE = PathState::MUST . 'ref:';

	private const UNTRACKED = "\0untracked";

	/**
	 * @return array<string, true>
	 */
	public static function of(
		Expr $expr,
		Frame $frame,
		PathState $state,
		TraceHooks $hooks,
		?string $assignedTo = null
	): array
	{
		if ($expr instanceof Variable) {
			if (!is_string($expr->name)) {
				return [];
			}

			return $expr->name === 'this'
				? self::thisOf($frame, $state)
				: $state->local($frame->activation(), $expr->name);
		}

		$global = $expr instanceof ArrayDimFetch ? self::globalOf($expr, $frame) : null;
		if ($global !== null) {
			return $state->local($global[0], $global[1]);
		}

		if ($expr instanceof Assign || $expr instanceof AssignRef) {
			return self::of(
				$expr->expr,
				$frame,
				$state,
				$hooks,
				$expr->var instanceof Variable && is_string($expr->var->name) ? $expr->var->name : null,
			);
		}

		if ($expr instanceof AssignOp\Coalesce || $expr instanceof Coalesce) {
			$left = $expr instanceof Coalesce ? $expr->left : $expr->var;
			$right = $expr instanceof Coalesce ? $expr->right : $expr->expr;

			return self::arm($left, $frame, $state, $hooks, $assignedTo)
				+ self::arm($right, $frame, $state, $hooks, $assignedTo);
		}

		if ($expr instanceof Ternary) {
			return self::arm($expr->if ?? $expr->cond, $frame, $state, $hooks, $assignedTo)
				+ self::arm($expr->else, $frame, $state, $hooks, $assignedTo);
		}

		if ($expr instanceof Match_) {
			$ids = [];
			foreach ($expr->arms as $arm) {
				$ids += self::arm($arm->body, $frame, $state, $hooks, $assignedTo);
			}

			return $ids;
		}

		if ($expr instanceof Expr\BinaryOp\Pipe) {
			return self::of(SummaryBuilder::piped($expr), $frame, $state, $hooks, $assignedTo);
		}

		if ($expr instanceof Expr\Clone_) {
			$clones = [];
			foreach (self::allocations(self::of($expr->expr, $frame, $state, $hooks)) as $source => $_) {
				$clones[self::cloneOf($source, $expr, $frame)] = true;
			}

			return $clones + $hooks->value($expr, $frame, $state, $assignedTo);
		}

		$called = $expr instanceof FuncCall ? CallableCreation::calledValue($expr) : null;
		if ($called !== null) {
			return self::of($called, $frame, $state, $hooks, $assignedTo);
		}

		if (CallableCreation::creates($expr)) {
			return [ValueId::callable($frame->getFile(), $expr->getStartFilePos()) => true];
		}

		if (self::isNoObject($expr)) {
			return [];
		}

		if ($expr instanceof CallLike) {
			$domain = $hooks->value($expr, $frame, $state, $assignedTo);

			return $domain === [] ? $state->local($frame->activation(), ValueId::result($expr)) : $domain;
		}

		if (
			(
				$expr instanceof PropertyFetch
				|| $expr instanceof NullsafePropertyFetch
			)
			&& $expr->name instanceof Identifier
		) {
			$domain = $hooks->value($expr, $frame, $state, $assignedTo);

			return self::field($expr->var, $expr->name->toString(), $frame, $state, $hooks, $domain !== [])
				+ $state->local($frame->activation(), ValueId::result($expr))
				+ $domain;
		}

		if ($expr instanceof ArrayDimFetch) {
			$kept = self::keptItem($expr, $frame, $state, $hooks, $assignedTo);
			if ($kept !== null) {
				return $kept;
			}

			$array = $expr->var;
			while ($array instanceof ArrayDimFetch) {
				$array = $array->var;
			}

			// An offset of an object a property holds is what the object answers for it (a container's child), an item of
			// an array a property holds is what the property was written.
			$value = $hooks->value($expr, $frame, $state, $assignedTo);

			return $value === [] && ($array instanceof PropertyFetch || $array instanceof NullsafePropertyFetch)
				&& $array->name instanceof Identifier
				? self::field(
					$array->var,
					$array->name->toString(),
					$frame,
					$state,
					$hooks,
					self::isNamed($array, $frame, $state, $hooks),
				)
				: $value;
		}

		return $hooks->value($expr, $frame, $state, $assignedTo);
	}

	/**
	 * A clone: an allocation of its own created at the clone (one per source object's class), whose fields are copied
	 * shallowly from the source's where the clone is assigned or returned.
	 */
	public static function cloneOf(string $source, Expr $clone, Frame $frame): string
	{
		return ValueId::allocation(
			ValueId::allocatedClass($source),
			$frame->getFile(),
			$clone->getStartFilePos(),
			false,
			$frame,
		);
	}

	/**
	 * The fields of the objects a clone copies, copied into the clones (but the fields named in $replaced).
	 *
	 * @param array<string, true> $replaced
	 */
	public static function copied(
		Expr $clone,
		Expr $source,
		Frame $frame,
		PathState $state,
		TraceHooks $hooks,
		array $replaced = []
	): PathState
	{
		foreach (self::allocations(self::of($source, $frame, $state, $hooks)) as $object => $_) {
			$copy = self::cloneOf($object, $clone, $frame);
			foreach ($state->fields($object) as $name => $held) {
				if (!isset($replaced[$name])) {
					$state = $state->withField($copy, $name, $held);
				}
			}
		}

		return $state;
	}

	/**
	 * @param array<string, true> $ids
	 * @return array<string, true>
	 */
	public static function allocations(array $ids): array
	{
		$allocations = [];
		foreach ($ids as $id => $_) {
			if (ValueId::isAllocation($id)) {
				$allocations[$id] = true;
			}
		}

		return $allocations;
	}

	/**
	 * Whether the trace keeps the object's fields, a callable aside: an allocation, or a domain's object its hooks say so
	 * of.
	 */
	public static function holdsFields(string $id, TraceHooks $hooks): bool
	{
		return ValueId::isAllocation($id) || (!ValueId::isCore($id) && $hooks->holdsFields($id));
	}

	/**
	 * @return array<string, true>
	 */
	private static function field(
		Expr $holder,
		string $name,
		Frame $frame,
		PathState $state,
		TraceHooks $hooks,
		bool $named
	): array
	{
		$held = [];
		foreach (self::of($holder, $frame, $state, $hooks) as $object => $_) {
			if (!$named || $object !== ValueId::ENTRY) {
				$held += $state->field($object, $name);
			}
		}

		return $held;
	}

	/**
	 * Whether the domain names the objects of a field of the traced object (TraceHooks::value() answers its read): the
	 * core then keeps nothing stored into it.
	 *
	 * @param PropertyFetch|NullsafePropertyFetch $fetch
	 */
	private static function isNamed(Expr $fetch, Frame $frame, PathState $state, TraceHooks $hooks): bool
	{
		return $hooks->value($fetch, $frame, $state, null) !== [];
	}

	/**
	 * Every object the given ones reach through the fields of the objects holding a traced value, themselves included.
	 *
	 * @param array<string, true> $ids
	 * @return array<string, true>
	 */
	public static function reachable(array $ids, PathState $state): array
	{
		if ($state->getHeap() === []) {
			return $ids;
		}

		$reached = $ids;
		$queue = $ids;
		while ($queue !== []) {
			$next = [];
			foreach ($queue as $object => $_) {
				$fields = $state->fields($object);
				$sealed = isset($fields[self::READABLE]);
				foreach ($fields as $name => $held) {
					if ($name === self::READABLE || ($sealed && strncmp($name, self::HELD, 6) === 0)) {
						continue;
					}

					foreach ($held as $id => $__) {
						if (!isset($reached[$id])) {
							$reached[$id] = true;
							$next[$id] = true;
						}
					}
				}
			}

			$queue = $next;
		}

		return $reached;
	}

	/**
	 * What one arm of an expression choosing among several values gives: an object the trace does not know where it
	 * knows none and the arm may be an object.
	 *
	 * @return array<string, true>
	 */
	private static function arm(
		Expr $expr,
		Frame $frame,
		PathState $state,
		TraceHooks $hooks,
		?string $assignedTo
	): array
	{
		return self::stored($expr, self::of($expr, $frame, $state, $hooks, $assignedTo));
	}

	/**
	 * What a local or a return holds of a value: the objects it may be, or an object the trace does not know where it
	 * knows none and the value may be an object.
	 *
	 * @param array<string, true> $ids
	 * @return array<string, true>
	 */
	public static function stored(Expr $expr, array $ids): array
	{
		return $ids === [] && !self::isNoObject($expr) ? [ValueId::UNKNOWN => true] : $ids;
	}

	/** A value that is never an object the hooks name: a scalar, an array, an operation's result. */
	private static function isNoObject(Expr $expr): bool
	{
		return $expr instanceof Scalar
			|| ($expr instanceof Expr\BinaryOp && !$expr instanceof Coalesce)
			|| ($expr instanceof Expr\Cast && !$expr instanceof Expr\Cast\Object_)
			|| $expr instanceof Expr\Array_
			|| $expr instanceof Expr\ConstFetch
			|| $expr instanceof Expr\ClassConstFetch
			|| $expr instanceof Expr\Isset_
			|| $expr instanceof Expr\Empty_
			|| $expr instanceof Expr\Instanceof_
			|| $expr instanceof Expr\BooleanNot
			|| $expr instanceof Expr\UnaryMinus
			|| $expr instanceof Expr\UnaryPlus
			|| $expr instanceof Expr\BitwiseNot
			|| $expr instanceof Expr\PreInc
			|| $expr instanceof Expr\PreDec
			|| $expr instanceof Expr\PostInc
			|| $expr instanceof Expr\PostDec;
	}

	/**
	 * @return array<string, true>
	 */
	public static function thisOf(Frame $frame, PathState $state): array
	{
		if ($frame->isFree()) {
			return [];
		}

		return $frame->isForeign() ? $state->local($frame->activation(), ValueId::THIS) : [ValueId::ENTRY => true];
	}

	/**
	 * The locals a statement assigns after the domain read it, its calls' results consumed: an assignment replaces what
	 * a local held, a list, `unset`, `static` or `global` leave it holding nothing traced.
	 */
	public static function assigned(
		Leaf $leaf,
		Frame $frame,
		PathState $state,
		TraceHooks $hooks,
		?ReflectionProvider $reflectionProvider = null
	): PathState
	{
		$stmt = $leaf->getStmt();
		$activation = $frame->activation();
		if ($stmt instanceof Expression || $stmt instanceof Return_) {
			foreach ($leaf->getCompleted() as $assignment) {
				$state = self::assignment($assignment, $frame, $state, $hooks, $reflectionProvider);
			}

			if ($stmt instanceof Return_) {
				if ($stmt->expr instanceof Expr\Clone_) {
					$state = self::copied($stmt->expr, $stmt->expr->expr, $frame, $state, $hooks);
				}

				$items = $stmt->expr === null ? null : self::items($stmt->expr, $frame, $state, $hooks);
				if ($items !== null) {
					$state = self::withItems(ValueId::RETURNED, $items, $activation, $state);
				}

				$state = $state->withLocal(
					$activation,
					ValueId::RETURNED,
					$stmt->expr === null ? [] : self::stored(
						$stmt->expr,
						self::of($stmt->expr, $frame, $state, $hooks),
					),
				);
			}
		} elseif ($stmt instanceof Unset_) {
			foreach ($stmt->vars as $var) {
				$state = self::cleared($var, $activation, self::unbound($var, $activation, $state));
			}
		} elseif ($stmt instanceof Static_) {
			foreach ($stmt->vars as $var) {
				$state = self::untracked(
					$var->var,
					$activation,
					self::cleared($var->var, $activation, self::unbound($var->var, $activation, $state)),
				);
			}
		} elseif ($stmt instanceof Global_) {
			$global = $frame->globalScope();
			foreach ($stmt->vars as $var) {
				$state = self::unbound($var, $activation, $state);
				if ($global === null || !$var instanceof Variable || !is_string($var->name)) {
					$state = self::untracked($var, $activation, self::cleared($var, $activation, $state));
				} elseif ($global->activation() !== $activation) {
					$state = self::cleared($var, $activation, $state)
						->withGlobal($activation, $var->name, $global->activation(), $var->name);
				}
			}
		}

		foreach ($state->locals($activation) as $name => $_) {
			if (strncmp($name, "\0call:", 6) === 0 || ArrayLocals::isOfResult($name)) {
				$state = $state->withLocal($activation, $name, []);
			}
		}

		return $state;
	}

	/**
	 * What one assignment writes, read when it completes: a store into a property replaces what it held where
	 * replaced() finds the one object it certainly writes, and adds to it otherwise.
	 *
	 * @param Assign|AssignRef|AssignOp $node
	 *
	 * @internal
	 */
	public static function assignment(
		Expr $node,
		Frame $frame,
		PathState $state,
		TraceHooks $hooks,
		?ReflectionProvider $reflectionProvider = null
	): PathState
	{
		if ($node instanceof Assign && $node->expr instanceof Expr\Clone_) {
			$state = self::copied($node->expr, $node->expr->expr, $frame, $state, $hooks);
		}

		$target = $node->var;
		if ($target instanceof List_ || $target instanceof Expr\Array_) {
			$targets = $node instanceof Assign ? ArrayLocals::targets($target) : null;
			$items = $targets === null ? null : self::items($node->expr, $frame, $state, $hooks);
			if ($targets === null || $items === null) {
				return self::cleared($target, $frame->activation(), $state);
			}

			foreach ($targets as $key => $name) {
				$state = self::toLocal($name, $items[1][$key] ?? [], $frame, $state, $hooks);
			}

			return $state;
		}

		$field = $target;
		while ($field instanceof ArrayDimFetch) {
			$field = $field->var;
		}

		if ($field instanceof PropertyFetch && $field->name instanceof Identifier) {
			$name = $field->name->toString();
			$objects = self::of($field->var, $frame, $state, $hooks);
			if ($node instanceof AssignRef) {
				$state = self::handedOut($objects, $state);
			}

			$named = isset($objects[ValueId::ENTRY]) && self::isNamed($field, $frame, $state, $hooks);
			$replaced = $node instanceof Assign && $field === $target && $reflectionProvider !== null && !$named
				? self::replaced($objects, $name, $frame, $state, $reflectionProvider)
				: null;
			if ($replaced !== null) {
				return $state->withFieldReplaced(
					$replaced,
					$name,
					self::stored($node->expr, self::of($node, $frame, $state, $hooks)),
				);
			}

			$stored = self::of($node, $frame, $state, $hooks);
			if ($stored === []) {
				return $state;
			}

			$kept = true;
			foreach ($objects as $object => $_) {
				$keeps = self::keepsFields($object, $hooks) && (!$named || $object !== ValueId::ENTRY);
				if (!$keeps || self::isEscaped($object, $state)) {
					$kept = false;
				}

				if ($keeps) {
					$state = $state->withField($object, $name, $stored);
				}
			}

			return $kept ? $state : self::handedOut($stored, $state);
		}

		$global = $target instanceof ArrayDimFetch ? self::globalOf($target, $frame) : null;
		if ($global !== null && $node instanceof Assign) {
			return $state->withLocal(
				$global[0],
				$global[1],
				self::stored($node->expr, self::of($node, $frame, $state, $hooks)),
			);
		}

		if (!$target instanceof Variable || !is_string($target->name)) {
			return $node instanceof AssignOp && !$node instanceof AssignOp\Coalesce
				? $state
				: self::handedOut(self::of($node, $frame, $state, $hooks), $state);
		}

		$activation = $frame->activation();
		if ($node instanceof AssignRef) {
			$state = $state->withoutGlobal($activation, $target->name);
			$global = $node->expr instanceof Variable && is_string($node->expr->name)
				? $state->globalOf($activation, $node->expr->name)
				: null;

			return $global === null
				? self::referenced($target->name, $node->expr, $frame, $state, $hooks)
				: self::cleared($target, $activation, $state)->withGlobal($activation, $target->name, ...$global);
		}

		$ids = $node instanceof AssignOp && !$node instanceof AssignOp\Coalesce
			? []
			: self::stored($node->expr, self::of($node, $frame, $state, $hooks));
		if ($node instanceof Assign && ArrayLocals::isKept($frame->getNode(), $target->name)) {
			$state = self::withItems(
				$target->name,
				self::items($node->expr, $frame, $state, $hooks) ?? [[ArrayLocals::UNKEPT => true], []],
				$activation,
				$state,
			);
		}

		return self::toLocal($target->name, $ids, $frame, $state, $hooks);
	}

	/**
	 * The one object a store into its property certainly writes, whose earlier value the store replaces.
	 *
	 * @param array<string, true> $objects
	 * @return string|null null where the store may write another object or another place: it adds to the field
	 */
	private static function replaced(
		array $objects,
		string $name,
		Frame $frame,
		PathState $state,
		ReflectionProvider $reflectionProvider
	): ?string
	{
		if (count($objects) !== 1) {
			return null;
		}

		$object = array_key_first($objects);
		$marks = $state->field(self::OBJECTS, $object);
		if (isset($marks[self::ESCAPED])) {
			return null;
		}

		if ($object === ValueId::ENTRY) {
			$class = $frame->isFree() ? null : $frame->getEntryClass();
		} elseif (ValueId::isAllocation($object) && !isset($marks[self::MANY]) && isset($marks[self::ONCE])) {
			$allocated = ValueId::allocatedClass($object);
			$class = $reflectionProvider->hasClass($allocated) ? $reflectionProvider->getClass($allocated) : null;
		} else {
			return null;
		}

		$native = $class === null ? null : $class->getNativeReflection();
		if ($native === null || !$native->hasProperty($name) || $native->hasMethod('__set')) {
			return null;
		}

		$property = $native->getProperty($name);

		return $property->isStatic() || $property->hasHooks() ? null : $object;
	}

	/** Whether the core keeps the object's fields: those holdsFields() says so of, and the traced object. */
	private static function keepsFields(string $id, TraceHooks $hooks): bool
	{
		return $id === ValueId::ENTRY || self::holdsFields($id, $hooks);
	}

	/**
	 * An object created by a `new` on the path: once, or again (a loop, a body entered again), so its id may be more than
	 * one object from there on.
	 */
	public static function created(string $id, PathState $state): PathState
	{
		$marks = $state->field(self::OBJECTS, $id);

		return $state->withField(
			self::OBJECTS,
			$id,
			[isset($marks[self::ONCE]) || isset($marks[self::MANY]) ? self::MANY : self::ONCE => true],
		);
	}

	/**
	 * Objects handed to code the trace does not read, with every object they reach: the traced object and allocations
	 * are marked escaped, so no later store into one replaces what it held.
	 *
	 * @param array<string, true> $ids
	 */
	public static function handedOut(array $ids, PathState $state): PathState
	{
		foreach (self::reachable($ids, $state) as $object => $_) {
			if ($object === ValueId::ENTRY || ValueId::isAllocation($object)) {
				$state = $state->withField(self::OBJECTS, $object, [self::ESCAPED => true]);
			}
		}

		return $state;
	}

	/**
	 * What expressions handed to code the trace does not read let it reach: the objects they may be and, for a property
	 * (or an element of one) handed as a place, the objects holding it.
	 *
	 * @param list<Expr> $handed
	 * @return array<string, true>
	 */
	public static function handedObjects(array $handed, Frame $frame, PathState $state, TraceHooks $hooks): array
	{
		$ids = [];
		foreach ($handed as $expr) {
			$ids += self::of($expr, $frame, $state, $hooks);
			$place = $expr;
			while ($place instanceof ArrayDimFetch) {
				$place = $place->var;
			}

			if ($place instanceof PropertyFetch || $place instanceof NullsafePropertyFetch) {
				$ids += self::of($place->var, $frame, $state, $hooks);
			}
		}

		return $ids;
	}

	/**
	 * The names of the variable a local is, on some path at least: itself and those a reference binds with it.
	 *
	 * @return array<string, true>
	 */
	public static function namesOf(string $name, string $activation, PathState $state): array
	{
		$names = $state->local($activation, self::REFERENCE . $name);
		unset($names[self::UNTRACKED]);

		return $names + [$name => true];
	}

	/** A variable a closure captures by reference, named by the closure and its name there. */
	public static function capture(string $closure, string $name): string
	{
		return $closure . "\0" . $name;
	}

	/**
	 * The path with captures known to be one variable, which outlives the frame that created it.
	 *
	 * @param array<string, true> $captures
	 */
	public static function sharing(array $captures, PathState $state): PathState
	{
		foreach ($captures as $capture => $_) {
			$state = $state->withField(self::SHARED, $capture, $captures);
		}

		return $state;
	}

	/**
	 * The captures one variable with the given one, itself included, through every frame that returned.
	 *
	 * @return array<string, array{string, string}> the closure and the name there
	 */
	public static function sharedWith(string $closure, string $name, PathState $state): array
	{
		$shared = [];
		$queue = [self::capture($closure, $name) => true];
		while ($queue !== []) {
			$capture = array_key_first($queue);
			unset($queue[$capture]);
			$end = (int) strrpos($capture, "\0");
			$shared[$capture] = [substr($capture, 0, $end), substr($capture, $end + 1)];
			$queue += array_diff_key($state->field(self::SHARED, $capture), $shared);
		}

		return $shared;
	}

	private static function isEscaped(string $object, PathState $state): bool
	{
		return isset($state->field(self::OBJECTS, $object)[self::ESCAPED]);
	}

	/**
	 * What a local holds from here on, and every name a reference binds with it.
	 *
	 * @param array<string, true> $ids
	 */
	public static function toLocal(
		string $name,
		array $ids,
		Frame $frame,
		PathState $state,
		TraceHooks $hooks
	): PathState
	{
		$activation = $frame->activation();
		$state = $state->withLocal($activation, $name, $ids);
		$must = $state->local($activation, self::MUST_REFERENCE . $name);
		foreach ($state->local($activation, self::REFERENCE . $name) as $alias => $_) {
			if ($alias === self::UNTRACKED) {
				$state = $ids === [] ? $state : self::handedOut($ids, $hooks->escaped($ids, $frame, $state));

				continue;
			}

			$state = $state->withLocal(
				$activation,
				$alias,
				isset($must[$alias]) ? $ids : $state->local($activation, $alias) + $ids,
			);
		}

		return $state;
	}

	/**
	 * What a local of the body keeps of an array by a literal key (ArrayLocals): what was stored under the key, and what
	 * the domain answers where the local may hold an array whose items are not kept.
	 *
	 * @return array<string, true>|null null when the read is of no kept local
	 */
	private static function keptItem(
		ArrayDimFetch $expr,
		Frame $frame,
		PathState $state,
		TraceHooks $hooks,
		?string $assignedTo
	): ?array
	{
		$key = ArrayLocals::key($expr->dim);
		if (
			$key === null
			|| !$expr->var instanceof Variable
			|| !is_string($expr->var->name)
			|| !ArrayLocals::isKept($frame->getNode(), $expr->var->name)
		) {
			return null;
		}

		$activation = $frame->activation();
		$marker = $state->local($activation, ArrayLocals::marker($expr->var->name));
		if ($marker === []) {
			return null;
		}

		$held = $state->local($activation, ArrayLocals::item($expr->var->name, $key));

		return isset($marker[ArrayLocals::UNKEPT]) ? $held + $hooks->value($expr, $frame, $state, $assignedTo) : $held;
	}

	/**
	 * The items an array value keeps by key with its marker: of an array literal, of a local keeping them, of a call
	 * whose body returned such an array.
	 *
	 * @return array{array<string, true>, array<array-key, array<string, true>>}|null null for any other value
	 */
	public static function items(Expr $expr, Frame $frame, PathState $state, TraceHooks $hooks): ?array
	{
		$literal = ArrayLocals::literal($expr);
		if ($literal !== null) {
			$items = [];
			foreach ($literal as $key => $value) {
				$items[(string) $key] = self::stored($value, self::of($value, $frame, $state, $hooks));
			}

			return [[ArrayLocals::KEPT => true], $items];
		}

		if ($expr instanceof Variable && is_string($expr->name)) {
			$name = ArrayLocals::isKept($frame->getNode(), $expr->name) ? $expr->name : null;
		} elseif ($expr instanceof CallLike) {
			$name = ValueId::result($expr);
		} else {
			return null;
		}

		return $name === null ? null : self::itemsOf($name, $frame->activation(), $state);
	}

	/**
	 * @return array{array<string, true>, array<array-key, array<string, true>>}|null
	 */
	public static function itemsOf(string $name, string $activation, PathState $state): ?array
	{
		$marker = $state->local($activation, ArrayLocals::marker($name));
		if ($marker === []) {
			return null;
		}

		$items = [];
		foreach ($state->locals($activation) as $local => $held) {
			if (ArrayLocals::isItemOf($local, $name)) {
				$items[ArrayLocals::itemKey($local, $name)] = $held;
			}
		}

		return [$marker, $items];
	}

	/**
	 * @param array{array<string, true>, array<array-key, array<string, true>>} $items
	 */
	public static function withItems(string $name, array $items, string $activation, PathState $state): PathState
	{
		foreach ($state->locals($activation) as $local => $_) {
			if (ArrayLocals::isItemOf($local, $name)) {
				$state = $state->withLocal($activation, $local, []);
			}
		}

		$state = $state->withLocal($activation, ArrayLocals::marker($name), $items[0]);
		foreach ($items[1] as $key => $held) {
			$state = $state->withLocal($activation, ArrayLocals::item($name, (string) $key), $held);
		}

		return $state;
	}

	/**
	 * `$a = &$b`: the two names are one variable from here on, so what either is assigned the other may hold; a
	 * reference to anything but a local (a property, an element) lets what the name is assigned out of sight.
	 */
	private static function referenced(
		string $name,
		Expr $referenced,
		Frame $frame,
		PathState $state,
		TraceHooks $hooks
	): PathState
	{
		$activation = $frame->activation();
		$state = self::unreferenced($name, $activation, $state)
			->withLocal($activation, $name, self::of($referenced, $frame, $state, $hooks));
		if (!$referenced instanceof Variable || !is_string($referenced->name) || $referenced->name === 'this') {
			$place = $referenced;
			while ($place instanceof ArrayDimFetch) {
				$place = $place->var;
			}

			if ($place instanceof PropertyFetch || $place instanceof NullsafePropertyFetch) {
				$state = self::handedOut(self::of($place->var, $frame, $state, $hooks), $state);
			}

			return $state->withLocal($activation, self::REFERENCE . $name, [self::UNTRACKED => true]);
		}

		$group = $state->local($activation, self::REFERENCE . $referenced->name) + [$referenced->name => true];
		$must = $state->local($activation, self::MUST_REFERENCE . $referenced->name) + [$referenced->name => true];
		foreach ($group as $member => $_) {
			if ($member !== self::UNTRACKED) {
				$state = $state->withLocal(
					$activation,
					self::REFERENCE . $member,
					$state->local($activation, self::REFERENCE . $member) + [$name => true],
				);
			}
		}

		foreach ($must as $member => $_) {
			$state = $state->withLocal(
				$activation,
				self::MUST_REFERENCE . $member,
				$state->local($activation, self::MUST_REFERENCE . $member) + [$name => true],
			);
		}

		return $state->withLocal($activation, self::REFERENCE . $name, $group)
			->withLocal($activation, self::MUST_REFERENCE . $name, isset($group[self::UNTRACKED]) ? [] : $must);
	}

	/** The path with a static or global variable marked as a reference to what outlives the body. */
	private static function untracked(Node $target, string $activation, PathState $state): PathState
	{
		return $target instanceof Variable && is_string($target->name)
			? $state->withLocal($activation, self::REFERENCE . $target->name, [self::UNTRACKED => true])
			: $state;
	}

	private static function unreferenced(string $name, string $activation, PathState $state): PathState
	{
		foreach ([self::REFERENCE, self::MUST_REFERENCE] as $prefix) {
			foreach ($state->local($activation, $prefix . $name) as $member => $_) {
				$others = $state->local($activation, $prefix . $member);
				unset($others[$name]);
				$state = $state->withLocal($activation, $prefix . $member, $others);
			}

			$state = $state->withLocal($activation, $prefix . $name, []);
		}

		return $state;
	}

	/**
	 * The script's activation and the name of the global a `$GLOBALS['name']` fetch names, null for another expression
	 * or outside a script.
	 *
	 * @return array{string, string}|null
	 */
	private static function globalOf(ArrayDimFetch $expr, Frame $frame): ?array
	{
		if (
			!$expr->var instanceof Variable
			|| $expr->var->name !== 'GLOBALS'
			|| !$expr->dim instanceof String_
		) {
			return null;
		}

		$global = $frame->globalScope();

		return $global === null ? null : [$global->activation(), $expr->dim->value];
	}

	/** The state with the variable no longer bound to a global. */
	private static function unbound(Node $target, string $activation, PathState $state): PathState
	{
		return $target instanceof Variable && is_string($target->name)
			? $state->withoutGlobal($activation, $target->name)
			: $state;
	}

	private static function cleared(Node $target, string $activation, PathState $state): PathState
	{
		if ($target instanceof Variable) {
			return is_string($target->name)
				? self::unreferenced($target->name, $activation, $state)->withLocal($activation, $target->name, [])
				: $state;
		}

		if ($target instanceof List_ || $target instanceof Expr\Array_) {
			foreach ($target->items as $item) {
				if ($item !== null) {
					$state = self::cleared($item->value, $activation, $state);
				}
			}
		}

		return $state;
	}

}
