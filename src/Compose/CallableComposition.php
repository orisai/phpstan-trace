<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

use OriPhpstan\Trace\Facts\Selection;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Ir\Assignment;
use OriPhpstan\Trace\Ir\CallableCreation;
use OriPhpstan\Trace\Ir\CallSite;
use OriPhpstan\Trace\Ir\Leaf;
use OriPhpstan\Trace\Ir\Node as IrNode;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Global_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedParameterReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\TrinaryLogic;
use PHPStan\Type\TypeCombinator;
use function array_filter;
use function array_key_first;
use function array_slice;
use function array_values;
use function assert;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function ltrim;
use function preg_match;
use function spl_object_id;
use function sprintf;
use function strpos;
use function strtolower;
use function substr;

/**
 * Callable values: a closure, a first-class callable or a callable array is created without running anything and runs
 * where it is invoked (`$callback()`), handed to a call (as an arm the path may skip) or run by an event.
 *
 * @internal
 */
trait CallableComposition
{

	/** @var array<string, array{Expr, Frame}> */
	private array $callables = [];

	/** @var array<int, list<Expr>> */
	private array $createdByCall = [];

	/** @var array<string, CallLike> */
	private array $synthesized = [];

	/** @var array<string, array{ClassMethod|Function_|Closure|ArrowFunction, bool}> */
	private array $assignedOnce = [];

	/** @var array<string, FuncCall> */
	private array $storeSites = [];

	/** @var array<string, bool> by the callable's id: whether it reaches anything but what it is handed */
	private array $reachingOutside = [];

	/** @var array<int, list<Closure|ArrowFunction>> */
	private array $createdBefore = [];

	/** @var array<int, array<string, true>> by body: the variables a closure or an arrow function it creates captures by value */
	private array $capturedByValue = [];

	/**
	 * @param list<Expr> $created
	 * @param bool $completing whether the statement creating them completes: a callable created before an assignment
	 *     of its operands is not created again
	 */
	private function created(array $created, Frame $frame, PathState $state, bool $completing = false): PathState
	{
		$activation = $frame->activation();
		foreach ($created as $expr) {
			$id = ValueId::callable($frame->getFile(), $expr->getStartFilePos());
			if ($state->local($activation, self::CREATED . $id) !== []) {
				if ($completing) {
					$state = $state->withLocal($activation, self::CREATED . $id, []);
				}

				continue;
			}

			$state = $this->creating($expr, $id, $frame, $state);
		}

		return $state;
	}

	/** A callable value created: what it captures by value and the object it is bound to are taken here. */
	private function creating(Expr $expr, string $id, Frame $frame, PathState $state): PathState
	{
		$activation = $frame->activation();
		$this->callables[$id] = [$expr, $frame];
		if ($this->readsTarget($this->creationTarget($expr, $frame, $state, null), $frame)) {
			$state = $state->withField($id, Values::READABLE, [Values::READABLE => true]);
		}

		if ($expr instanceof Closure || $expr instanceof ArrowFunction) {
			foreach (self::captures($expr) as $name => $byReference) {
				$state = $state->withField(
					$id,
					$byReference ? $name : Values::HELD . $name,
					$state->local($activation, $name),
				);
				if ($byReference) {
					$state = $state->withLocal(
						$activation,
						self::BY_REFERENCE,
						$state->local($activation, self::BY_REFERENCE) + [$id => true],
					);
				}
			}

			return !$expr->static && $frame->isForeign()
				? $state->withField($id, self::BOUND, $state->local($activation, ValueId::THIS))
				: $state;
		}

		$receiver = $expr instanceof MethodCall
			? $expr->var
			: ($expr instanceof Array_ ? (CallableCreation::methodArray($expr)[0] ?? null) : null);
		if ($receiver === null || $receiver instanceof ClassConstFetch || self::isOwnReceiver($receiver, $frame)) {
			return $state;
		}

		return $state->withField($id, self::BOUND, Values::of($receiver, $frame, $state, $this->hooks));
	}

	/**
	 * What a frame leaving leaves in the variables the closures it created capture by reference is what they hold when
	 * such a closure runs later; the closures share the variable from there on.
	 */
	private function capturedAtExit(Frame $frame, PathState $state): PathState
	{
		$activation = $frame->activation();
		$closures = $state->local($activation, self::BY_REFERENCE);
		if ($closures === []) {
			return $state;
		}

		$captures = [];
		$own = $frame->getNode();
		if ($own instanceof Closure) {
			$closures[ValueId::callable($frame->getFile(), $own->getStartFilePos())] = true;
		}

		foreach ($closures as $id => $_) {
			$closure = $this->callables[$id][0] ?? null;
			foreach ($closure instanceof Closure ? self::captures($closure) : [] as $name => $byReference) {
				if ($byReference) {
					$captures[$name][Values::capture($id, $name)] = true;
					$state = $state->withField($id, $name, $state->local($activation, $name));
				}
			}
		}

		foreach ($captures as $name => $shared) {
			foreach (Values::namesOf($name, $activation, $state) as $alias => $_) {
				$shared += $captures[$alias] ?? [];
			}

			$state = count($shared) > 1 ? Values::sharing($shared, $state) : $state;
		}

		return $state;
	}

	/**
	 * What a variable a closure captures by reference may hold when it runs: what the frames that returned left in it,
	 * and what the frame holds in it that still runs.
	 *
	 * @return array<string, true>
	 */
	private function sharedHeld(string $id, string $name, PathState $state): array
	{
		$ids = [];
		foreach (Values::sharedWith($id, $name, $state) as [$closure, $variable]) {
			$ids += $state->field($closure, $variable);
			$creation = $this->callables[$closure][1] ?? null;
			if ($creation !== null && isset($this->live[$creation->activation()])) {
				$ids += $state->local($creation->activation(), $variable);
			}
		}

		return $ids;
	}

	/**
	 * What a closure run assigned to the variables it captures by reference: what the frame creating it holds after,
	 * when that runs, and what every closure sharing the variable may find once a frame returned.
	 *
	 * @param Closure|ArrowFunction $closure
	 * @param string|null $id the callable value the path created
	 */
	private function capturedBack($closure, ?string $id, Frame $frame, Frame $creation, Flow $flow): Flow
	{
		$names = [];
		foreach ($closure instanceof Closure ? self::captures($closure) : [] as $name => $byReference) {
			if ($byReference) {
				$names[] = $name;
			}
		}

		$live = isset($this->live[$creation->activation()]);
		if ($names === [] || ($id === null && !$live)) {
			return $flow;
		}

		$out = new Flow();
		foreach ($flow->buckets() as $bucket) {
			foreach ($flow->states($bucket) as $state) {
				foreach ($names as $name) {
					$left = $state->local($frame->activation(), $name);
					$shared = $id === null ? [] : Values::sharedWith($id, $name, $state);
					$state = !$live || count($shared) > 1
						? $this->sharedLeft($shared, $left, $state)
						: $this->leftIn($creation, $name, $left, $state);
				}

				$out->add($bucket, $state, '');
			}
		}

		return $out;
	}

	/**
	 * @param array<string, array{string, string}> $shared
	 * @param array<string, true> $ids
	 */
	private function sharedLeft(array $shared, array $ids, PathState $state): PathState
	{
		foreach ($shared as [$closure, $name]) {
			$state = $state->withField($closure, $name, $ids);
			$creation = $this->callables[$closure][1] ?? null;
			if ($creation !== null && isset($this->live[$creation->activation()])) {
				$state = $this->leftIn(
					$creation,
					$name,
					$state->local($creation->activation(), $name) + $ids,
					$state,
				);
			}
		}

		return $state;
	}

	/**
	 * @param array<string, true> $ids
	 */
	private function leftIn(Frame $frame, string $name, array $ids, PathState $state): PathState
	{
		return $state->local($frame->activation(), $name) === $ids
			? $state
			: Values::toLocal($name, $ids, $frame, $state, $this->hooks);
	}

	/**
	 * The closures of the calls and the statement an assignment completes in that PHP creates before it and that
	 * capture by value the variable it writes, created where PHP creates them, before the write.
	 *
	 * @param list<IrNode> $program
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private function createdBefore(array $program, int $index, Assignment $node, Frame $frame, array $states): array
	{
		$created = $this->capturesByValue($frame, $node)
			? $this->createdBefore[spl_object_id($node)] ??= self::capturingBefore($program, $index, $node)
			: [];
		if ($created === []) {
			return $states;
		}

		$out = [];
		foreach ($states as $state) {
			foreach ($created as $expr) {
				$id = ValueId::callable($frame->getFile(), $expr->getStartFilePos());
				$state = $this->creating($expr, $id, $frame, $state)
					->withLocal($frame->activation(), self::CREATED . $id, [self::CREATED => true]);
			}

			$out[] = $state;
		}

		return $out;
	}

	/** Whether a closure or an arrow function the body creates captures the variable the assignment writes by value. */
	private function capturesByValue(Frame $frame, Assignment $node): bool
	{
		$body = $frame->getNode();
		$captured = $this->capturedByValue[spl_object_id($body)] ??= self::capturedByValueIn($body);
		$var = $node->getAssignment()->var;

		return $var instanceof Variable && is_string($var->name) && isset($captured[$var->name]);
	}

	/**
	 * @return array<string, true>
	 */
	private static function capturedByValueIn(FunctionLike $body): array
	{
		$captured = [];
		foreach (CallableCreation::in($body->getStmts() ?? []) as $expr) {
			if ($expr instanceof Closure || $expr instanceof ArrowFunction) {
				foreach (self::captures($expr) as $name => $byReference) {
					if (!$byReference) {
						$captured[$name] = true;
					}
				}
			}
		}

		return $captured;
	}

	/**
	 * @param list<IrNode> $program
	 * @return list<Closure|ArrowFunction>
	 */
	private static function capturingBefore(array $program, int $index, Assignment $node): array
	{
		$assignment = $node->getAssignment();
		if (!$assignment->var instanceof Variable || !is_string($assignment->var->name)) {
			return [];
		}

		$name = $assignment->var->name;
		$start = $assignment->getStartFilePos();
		$created = [];
		foreach (array_slice($program, $index + 1) as $later) {
			$completing = $later instanceof CallSite
				? $later->getCall()
				: ($later instanceof Leaf ? $later->getStmt() : null);
			if (
				$completing === null
				|| $completing->getStartFilePos() > $start
				|| $completing->getEndFilePos() < $assignment->getEndFilePos()
			) {
				continue;
			}

			foreach (CallableCreation::in([$completing]) as $expr) {
				if (
					($expr instanceof Closure || $expr instanceof ArrowFunction)
					&& $expr->getEndFilePos() < $start
					&& (self::captures($expr)[$name] ?? true) === false
					&& !in_array($expr, $created, true)
				) {
					$created[] = $expr;
				}
			}

			if ($later instanceof Leaf) {
				break;
			}
		}

		return $created;
	}

	/**
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private function createdInArguments(CallLike $call, Frame $frame, array $states): array
	{
		if ($call->isPartialFunctionApplication()) {
			return $states;
		}

		$created = $this->createdByCall[spl_object_id($call)] ??= CallableCreation::in($call->getArgs());
		if ($created === []) {
			return $states;
		}

		$out = [];
		foreach ($states as $state) {
			$out[] = $this->created($created, $frame, $state);
		}

		return $out;
	}

	/**
	 * The variables a closure captures, by value or by reference: its `use` variables, or every variable an arrow
	 * function reads that is not its parameter.
	 *
	 * @param Closure|ArrowFunction $closure
	 * @return array<string, bool> true for a variable captured by reference
	 */
	private static function captures($closure): array
	{
		$captured = [];
		if ($closure instanceof Closure) {
			foreach ($closure->uses as $use) {
				if (is_string($use->var->name)) {
					$captured[$use->var->name] = $use->byRef;
				}
			}

			return $captured;
		}

		$parameters = [];
		foreach ($closure->params as $param) {
			if ($param->var instanceof Variable && is_string($param->var->name)) {
				$parameters[$param->var->name] = true;
			}
		}

		foreach ((new NodeFinder())->findInstanceOf([$closure->expr], Variable::class) as $variable) {
			if (is_string($variable->name) && $variable->name !== 'this' && !isset($parameters[$variable->name])) {
				$captured[$variable->name] = false;
			}
		}

		return $captured;
	}

	private static function isOwnReceiver(Expr $receiver, Frame $frame): bool
	{
		return $receiver instanceof Variable
			&& $receiver->name === 'this'
			&& !$frame->isForeign()
			&& !$frame->isFree();
	}

	/**
	 * What a callable value may be on the path.
	 *
	 * @return array{list<CallableTarget>, bool} the targets and whether they are all it may be: a callable written in
	 *     place is all it is, a value read from a local or a field may also be one the trace does not know
	 */
	private function callableTargets(Expr $callee, Frame $frame, PathState $state): array
	{
		if (CallableCreation::creates($callee)) {
			$target = $this->creationTarget($callee, $frame, $state, null);

			return $target === null ? [[], false] : [[$target], true];
		}

		if ($callee instanceof String_) {
			$target = $this->namedTarget($callee->value, $frame);

			return $target === null ? [[], false] : [[$target], true];
		}

		$ids = Values::of($callee, $frame, $state, $this->hooks);
		$targets = [];
		foreach ($ids as $id => $_) {
			if (ValueId::isAllocation($id)) {
				$class = $this->objectClass([$id => true]);
				if ($class !== null && $class->hasNativeMethod('__invoke')) {
					$targets[] = CallableTarget::object([$id => true], '__invoke', $class);
				}

				continue;
			}

			$known = ValueId::isCallable($id) ? ($this->callables[$id] ?? null) : null;
			$target = $known === null ? null : $this->creationTarget($known[0], $known[1], $state, $id);
			if ($target !== null) {
				$targets[] = $target;
			}
		}

		if ($callee instanceof New_ && $callee->class instanceof Name) {
			$class = $this->reflectionProvider->hasClass($callee->class->toString())
				? $this->reflectionProvider->getClass($callee->class->toString())
				: null;

			return $class !== null && $class->hasNativeMethod('__invoke')
				? [[CallableTarget::object($ids, '__invoke', $class)], true]
				: [[], false];
		}

		if ($targets === [] && $ids === []) {
			$class = $this->hooks->receiverClass($callee, $frame);
			if ($class !== null && $class->hasNativeMethod('__invoke')) {
				$targets[] = CallableTarget::object([], '__invoke', $class);
			}
		}

		$exact = $callee instanceof Variable
			&& is_string($callee->name)
			&& count($ids) === 1
			&& count($targets) === 1
			&& ValueId::isCallable(array_key_first($ids))
			&& $this->isAssignedOnce($frame, $callee->name);

		return [$targets, $exact];
	}

	/** A function name or `Class::method` naming a callable. */
	private function namedTarget(string $name, Frame $frame): ?CallableTarget
	{
		if (preg_match(
			'~^\\\\?[a-z_\\x80-\\xff][\\w\\x80-\\xff\\\\]*(::[a-z_\\x80-\\xff][\\w\\x80-\\xff]*)?$~i',
			$name,
		) !== 1) {
			return null;
		}

		$separator = strpos($name, '::');
		if ($separator !== false) {
			return $this->classMethodTarget(substr($name, 0, $separator), substr($name, $separator + 2), $frame);
		}

		$function = $this->callees->functionOf(new FuncCall(new Name($name)));

		return $function === null ? null : CallableTarget::function($function->getName());
	}

	/**
	 * Whether the local holds a callable written once in the body, never written another way, aliased, passed on or
	 * reached as any local: wherever it holds that callable, it holds only that one.
	 */
	private function isAssignedOnce(Frame $frame, string $name): bool
	{
		$node = $frame->getNode();
		$key = spl_object_id($node) . "\0" . $name;
		$known = $this->assignedOnce[$key] ?? null;
		if ($known !== null && $known[0] === $node) {
			return $known[1];
		}

		$assigned = Selection::assignedOnceAsCallableComposition(VariableEffects::of($node), $name);
		$this->assignedOnce[$key] = [$node, $assigned];

		return $assigned;
	}

	/**
	 * Whether the closure the argument hands may get its `$this` bound to another object (`Closure::bind()` to anything
	 * but `$this`, a parameter PHPStan knows binds it, `@param-closure-this`): it is then not run as written.
	 */
	private function rebinds(CallLike $call, Arg $arg, int $position, Frame $frame, PathState $state): bool
	{
		if (
			$call instanceof StaticCall
			&& $call->class instanceof Name
			&& strtolower(ltrim($call->class->toString(), '\\')) === 'closure'
			&& $call->name instanceof Identifier
			&& $call->name->toLowerString() === 'bind'
		) {
			$bound = $call->getArgs()[1]->value ?? null;

			return $position === 0
				&& !($bound instanceof Variable && $bound->name === 'this' && !$frame->isForeign() && !$frame->isFree());
		}

		[$positions, $names] = $this->boundThis($call, $frame, $state);

		return $arg->name === null ? isset($positions[$position]) : isset($names[$arg->name->toString()]);
	}

	/**
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private function rebound(Expr $closure, Frame $frame, array $states): array
	{
		$out = [];
		foreach ($states as $state) {
			$ids = [];
			foreach (Values::of($closure, $frame, $state, $this->hooks) as $id => $_) {
				if (!ValueId::isCallable($id)) {
					continue;
				}

				foreach ($state->fields($id) as $name => $held) {
					if ($name !== Values::READABLE) {
						$ids += $held;
					}
				}
			}

			$out[] = $ids === [] ? $state : $this->hooks->escaped($ids, $frame, $state);
		}

		return $out;
	}

	/**
	 * The callee's parameters binding the `$this` of the closure they take.
	 *
	 * @return array{array<int, true>, array<string, true>} by position and by name, none where the callee is not known
	 */
	private function boundThis(CallLike $call, Frame $frame, PathState $state): array
	{
		if ($call instanceof FuncCall) {
			$function = $this->callees->functionOf($call);

			return $function === null ? [[], []] : $this->callees->boundThisOfFunction($function);
		}

		if ($call instanceof New_) {
			$class = $call->class instanceof Name && $this->reflectionProvider->hasClass($call->class->toString())
				? $this->reflectionProvider->getClass($call->class->toString())
				: null;
			$name = '__construct';
		} elseif ($call instanceof StaticCall) {
			$class = $call->class instanceof Name ? $this->namedClass($call->class->toString(), $frame) : null;
			$name = $call->name instanceof Identifier ? $call->name->toString() : null;
		} else {
			assert($call instanceof MethodCall || $call instanceof NullsafeMethodCall);
			$class = $call->var instanceof Variable && $call->var->name === 'this' && !$frame->isFree()
				? $frame->getEntryClass()
				: $this->receiverClass($call->var, $frame, $state);
			$name = $call->name instanceof Identifier ? $call->name->toString() : null;
		}

		return $class !== null && $name !== null
			? $this->callees->boundThisOfMethod($class, $name)
			: [[], []];
	}

	private function namedClass(string $name, Frame $frame): ?ClassReflection
	{
		$lower = strtolower($name);
		if ($lower === 'static' || $lower === 'self' || $lower === 'parent') {
			if ($frame->isFree()) {
				return null; // @codeCoverageIgnore malformed code: self/static/parent outside a class is a compile error
			}

			return $lower === 'static'
				? $frame->getEntryClass()
				: ($lower === 'self' ? $frame->getLexicalClass() : $frame->getLexicalClass()->getParentClass());
		}

		return $this->reflectionProvider->hasClass($name) ? $this->reflectionProvider->getClass($name) : null;
	}

	/**
	 * The flow of call_user_func() and call_user_func_array(): the callable they are given runs once, with the arguments
	 * given.
	 *
	 * @param list<PathState> $states
	 * @return Flow|null null for any other function
	 */
	private function userFunction(FunctionReflection $function, FuncCall $call, Frame $frame, array $states): ?Flow
	{
		$lower = strtolower($function->getName());
		$args = $call->getArgs();
		if (($lower !== 'call_user_func' && $lower !== 'call_user_func_array') || !isset($args[0])) {
			return null;
		}

		$passed = array_slice($args, 1);
		$unbound = [];
		if ($lower === 'call_user_func_array') {
			$array = $passed[0]->value ?? null;
			$passed = $array instanceof Array_ ? self::spread($array) : null;
			if ($passed === null) {
				$passed = [];
				if ($array !== null) {
					$unbound[] = $array;
				}
			}
		}

		$flow = $this->runCallableValue(
			$args[0]->value,
			$call,
			$passed,
			true,
			sprintf('in a callable %s calls, which may be another one', $frame->label()),
			$frame,
			$states,
		);
		if ($unbound === []) {
			return $flow;
		}

		$opaque = new OpaqueCall($call, OpaqueCall::UNBOUND, null, $unbound);
		$out = new Flow();
		foreach ($flow->buckets() as $bucket) {
			foreach ($flow->states($bucket) as $state) {
				$out->add($bucket, $this->hooks->opaqueCall($opaque, $frame, $state), '');
			}
		}

		return $out;
	}

	/**
	 * The arguments an array literal spreads into.
	 *
	 * @return list<Arg>|null null when its items cannot be read as arguments
	 */
	private static function spread(Array_ $array): ?array
	{
		$args = [];
		foreach ($array->items as $item) {
			if ($item->byRef || $item->unpack) {
				return null;
			}

			if ($item->key === null) {
				$args[] = new Arg($item->value, false, false, $item->getAttributes());
			} elseif ($item->key instanceof String_) {
				$args[] = new Arg(
					$item->value,
					false,
					false,
					$item->getAttributes(),
					new Identifier($item->key->value),
				);
			} else {
				return null;
			}
		}

		return $args;
	}

	/**
	 * Callables handed to code the trace does not read: one it keeps to run later (PHPStan's later-invoked callable
	 * parameters) lets what it holds out of sight, one it invokes before it returns runs as the arm at the call alone.
	 *
	 * @param list<ParameterReflection> $parameters
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private function keptCallables(array $parameters, bool $method, CallLike $call, Frame $frame, array $states): array
	{
		$reason = sprintf('in a callback %s passes to a call, which may not run it', $frame->label());
		$last = $parameters[count($parameters) - 1] ?? null;
		foreach ($call->getArgs() as $position => $arg) {
			$parameter = $parameters[$position] ?? ($last !== null && $last->isVariadic() ? $last : null);
			if ($arg->name !== null) {
				foreach ($parameters as $candidate) {
					$parameter = $candidate->getName() === $arg->name->toString() ? $candidate : $parameter;
				}
			}

			if ($parameter === null || !TypeCombinator::removeNull($parameter->getType())->isCallable()->yes()) {
				continue;
			}

			if ($arg->value instanceof String_) {
				$states = $this->runCallableValue($arg->value, $call, [], false, $reason, $frame, $states)->states(
					Flow::NEXT,
				);

				continue;
			}

			$invoked = $parameter instanceof ExtendedParameterReflection
				? $parameter->isImmediatelyInvokedCallable()
				: TrinaryLogic::createMaybe();
			if ($invoked->yes() || ($invoked->maybe() && !$method)) {
				continue;
			}

			$kept = [];
			foreach ($states as $state) {
				$ids = [];
				foreach (Values::of($arg->value, $frame, $state, $this->hooks) as $id => $_) {
					if (ValueId::isCallable($id)) {
						$ids += $this->releasedBy($id, $state);
					}
				}

				$kept[] = $ids === [] ? $state : $this->hooks->escaped($ids, $frame, $state);
			}

			$states = $kept;
		}

		return $states;
	}

	/**
	 * What a callable kept by unread code lets out of sight: what it captures by reference when the trace reads its
	 * body, everything it holds otherwise.
	 *
	 * @return array<string, true>
	 */
	private function releasedBy(string $id, PathState $state): array
	{
		if ($state->field($id, Values::READABLE) === []) {
			return $state->fields($id) === [] ? [] : [$id => true];
		}

		$known = $this->callables[$id] ?? null;
		$closure = $known !== null && ($known[0] instanceof Closure || $known[0] instanceof ArrowFunction)
			? $known[0]
			: null;
		$released = [];
		foreach ($closure === null ? [] : self::captures($closure) as $name => $byReference) {
			if ($byReference) {
				$released += $state->field($id, $name);
			}
		}

		return $released;
	}

	/**
	 * Whether the trace reads the body of what a callable runs: a first-party closure without `goto`, a first-party
	 * method or function with a body.
	 */
	private function readsTarget(?CallableTarget $target, Frame $creation): bool
	{
		if ($target === null) {
			return false;
		}

		$closure = $target->getClosure();
		if ($closure !== null) {
			return $this->readsBody($closure, $creation->getFile());
		}

		$method = $target->getMethod();
		if ($target->getKind() === CallableTarget::OBJECT) {
			$class = $target->getClass();
			$method = $class === null ? null : $this->calls->nativeMethodOn($class, $target->getName());
		} elseif (
			$target->getKind() === CallableTarget::STATIC
			&& $this->reflectionProvider->hasClass($target->getClassName())
		) {
			$method = $this->calls->nativeMethodOn(
				$this->reflectionProvider->getClass($target->getClassName()),
				$target->getName(),
			);
		}

		$file = $method === null ? false : $method->getFileName();
		if ($method !== null) {
			return !$method->isAbstract() && $file !== false && $this->boundary->isFirstParty($file);
		}

		if ($target->getKind() !== CallableTarget::FUNCTION) {
			return false;
		}

		$function = $this->callees->functionOf(new FuncCall(new FullyQualified($target->getName())));
		$file = $function === null ? null : $function->getFileName();

		return $file !== null && $this->boundary->isFirstParty($file);
	}

	/**
	 * Whether the trace follows a store into a property of the holder: the traced object, whose class runs what it keeps
	 * there (its events, its signals), or objects whose fields the trace keeps.
	 *
	 * @param list<PathState> $states
	 */
	private function followsStoresInto(Expr $holder, Frame $frame, array $states): bool
	{
		if ($holder instanceof Variable && $holder->name === 'this' && !$frame->isForeign() && !$frame->isFree()) {
			return true;
		}

		foreach ($states as $state) {
			$ids = Values::of($holder, $frame, $state, $this->hooks);
			if ($ids === [] || Values::allocations($ids) !== $ids) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Callables whose body the trace reads, stored where the trace does not follow them (a property of an object it does
	 * not keep, a static or global, an element, a value returned to unread code): each runs as an arm where it is stored.
	 *
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private function storedCallables(Stmt $stmt, Leaf $leaf, Frame $frame, array $states): array
	{
		$stored = [];
		foreach ($leaf->getAssignments() as $assignment) {
			$target = $assignment->var;
			while ($target instanceof ArrayDimFetch) {
				$target = $target->var;
			}

			if (
				$this->callables !== []
				&& $target instanceof PropertyFetch
				&& !$assignment instanceof AssignOp
				&& !self::isEventAppend($assignment->var, $target)
			) {
				foreach ($states as $index => $state) {
					$states[$index] = $this->keptLater($this->readCallables($assignment->expr, $frame, $state), $state);
				}
			}

			if (
				!$target instanceof Variable
				&& !$target instanceof List_
				&& !$target instanceof Array_
				&& !$assignment instanceof AssignOp
				&& !($target instanceof PropertyFetch && $this->followsStoresInto($target->var, $frame, $states))
			) {
				$stored[] = $assignment->expr;
			}
		}

		if ($stmt instanceof Return_ && $stmt->expr !== null && $frame->getCaller() === null) {
			$stored[] = $stmt->expr;
		}

		if ($stored === []) {
			return $states;
		}

		$reason = sprintf('in a callback %s stores, which may run later', $frame->label());
		$hidden = "\0stored:" . spl_object_id($stmt);
		$site = $this->storeSites[$hidden] ??= new FuncCall(new Variable($hidden), [], $stmt->getAttributes());
		$out = [];
		foreach ($states as $state) {
			$ids = [];
			foreach ($stored as $expr) {
				$ids += $this->readCallables($expr, $frame, $state);
			}

			if ($ids === []) {
				$out[] = $state;

				continue;
			}

			$state = $this->keptLater($ids, $state);
			$flow = $this->runCallableValue(
				new Variable($hidden),
				$site,
				[],
				false,
				$reason,
				$frame,
				[$state->withLocal($frame->activation(), $hidden, $ids)],
			);
			foreach ($flow->states(Flow::NEXT) as $ran) {
				$out[] = $ran->withLocal($frame->activation(), $hidden, []);
			}
		}

		return $out;
	}

	/**
	 * The callables whose body the trace reads the stored value may be or hold.
	 *
	 * @return array<string, true>
	 */
	private function readCallables(Expr $stored, Frame $frame, PathState $state): array
	{
		$ids = [];
		foreach ($this->held($stored, $frame, $state) as $id => $_) {
			if (ValueId::isCallable($id) && $state->field($id, Values::READABLE) !== []) {
				$ids[$id] = true;
			}
		}

		return $ids;
	}

	/** `$object->onChange[] = …`: the handler runs where the event fires. */
	private static function isEventAppend(Expr $target, PropertyFetch $property): bool
	{
		return $target instanceof ArrayDimFetch
			&& $property->name instanceof Identifier
			&& preg_match('~^on[A-Z]~', $property->name->toString()) === 1;
	}

	/**
	 * Whether a callable run later may reach anything but what it is handed then.
	 *
	 * @param array<string, true> $asked the methods asked about already
	 */
	private function reachesOutside(Expr $callable, Frame $creation, PathState $state, array $asked = []): bool
	{
		if ($callable instanceof Closure || $callable instanceof ArrowFunction) {
			return self::captures($callable) !== []
				|| $this->bodyReachesOutside($callable->getStmts(), $creation, $state, $asked);
		}

		$target = $this->creationTarget($callable, $creation, $state, null);
		$method = $target === null ? null : $target->getMethod();
		if (
			$method === null
			|| !(
				$method->isFinal()
				|| $method->isPrivate()
				|| $this->entryClass->isFinalByKeyword()
			)
		) {
			return true;
		}

		$key = self::methodLabel($method);
		if (isset($asked[$key])) {
			return false;
		}

		$body = $this->summaries->methodNode(
			(string) $method->getFileName(),
			(int) $method->getStartLine(),
			$method->getName(),
			$method->getDeclaringClass()->getName(),
		);

		return $body === null
			|| $this->bodyReachesOutside($body->getStmts() ?? [], $creation, $state, $asked + [$key => true]);
	}

	/**
	 * @param array<Node> $nodes
	 * @param array<string, true> $asked
	 */
	private function bodyReachesOutside(array $nodes, Frame $creation, PathState $state, array $asked): bool
	{
		foreach ($nodes as $node) {
			if (
				($node instanceof FuncCall && !$node->isFirstClassCallable())
				|| $node instanceof StaticCall
				|| $node instanceof New_
				|| $node instanceof StaticPropertyFetch
				|| $node instanceof Global_
				|| $node instanceof Include_
				|| $node instanceof Eval_
				|| ($node instanceof Variable
					&& ($node->name instanceof Expr || $node->name === 'this' || $node->name === 'GLOBALS'))
			) {
				return true;
			}

			if ($node instanceof Array_ || $node instanceof MethodCall) {
				$own = $node instanceof Array_ ? (CallableCreation::methodArray($node)[0] ?? null) : $node->var;
				if (
					$own instanceof Variable
					&& $own->name === 'this'
					&& CallableCreation::creates($node)
					&& !$this->reachesOutside($node, $creation, $state, $asked)
				) {
					continue;
				}
			}

			foreach ($node->getSubNodeNames() as $name) {
				// @phpstan-ignore property.dynamicName
				$children = $node->$name;
				$children = is_array($children) ? $children : [$children];
				$children = array_filter($children, static fn ($child): bool => $child instanceof Node);
				if ($children !== [] && $this->bodyReachesOutside($children, $creation, $state, $asked)) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param array<string, true> $ids
	 */
	private function keptLater(array $ids, PathState $state): PathState
	{
		foreach ($ids as $id => $_) {
			[$callable, $creation] = $this->callables[$id];
			$this->reachingOutside[$id] ??= $this->reachesOutside($callable, $creation, $state);
			if (!$this->reachingOutside[$id]) {
				unset($ids[$id]);
			}
		}

		return $ids === [] ? $state : $state->withLocal(
			self::LATER,
			self::LATER,
			$state->local(self::LATER, self::LATER) + $ids,
		);
	}

	/**
	 * The callables handed to a call whose body is not entered, but for one PHPStan knows it invokes before it returns:
	 * the path keeps them to its end (laterRun()).
	 *
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private function laterHanded(CallLike $call, Frame $frame, array $states): array
	{
		if ($this->callables === [] || $states === [] || $call->isPartialFunctionApplication()) {
			return $states;
		}

		foreach (array_values($call->getArgs()) as $position => $arg) {
			if ($arg->value instanceof Scalar || $arg->value instanceof ConstFetch) {
				continue;
			}

			$rebinds = null;
			foreach ($states as $index => $state) {
				$ids = [];
				foreach (Values::of($arg->value, $frame, $state, $this->hooks) as $id => $_) {
					if (ValueId::isCallable($id) && $state->field($id, Values::READABLE) !== []) {
						$ids[$id] = true;
					}
				}

				if ($ids === []) {
					continue;
				}

				$rebinds ??= $this->rebinds($call, $arg, $position, $frame, $state);
				if (!$rebinds && !$this->invokesBeforeReturning($call, $position, $frame, $state)) {
					$states[$index] = $this->keptLater($ids, $state);
				}
			}
		}

		return $states;
	}

	/** As PHPStan takes it: a function's callable parameter unless declared otherwise, a method's only when declared so. */
	private function invokesBeforeReturning(CallLike $call, int $position, Frame $frame, PathState $state): bool
	{
		$taking = $this->arguments->parameter(
			$call,
			$position,
			VariableEffects::of($frame->getNode()),
			$frame->isFree() ? null : $frame->getLexicalClass(),
			fn (Expr $receiver): ?ClassReflection => $this->receiverClassOf($receiver, $frame)
				?? $this->receiverClass($receiver, $frame, $state),
			function (string $file): void {
				$this->readFiles[$file] = true;
			},
		);
		if ($taking === null) {
			return false;
		}

		[$callee, $name] = $taking;
		foreach ($callee->getVariants()[0]->getParameters() as $parameter) {
			if ($parameter->getName() === $name) {
				$invoked = $parameter->isImmediatelyInvokedCallable();

				return $invoked->yes() || ($invoked->maybe() && $callee instanceof FunctionReflection);
			}
		}

		return false;
	}

	/**
	 * The ways out of a body the driver entered, the callables each path kept run there as arms it may skip: a second
	 * time where the first run changed the path, as each may run again and after another one.
	 */
	private function laterRun(Flow $flow, Frame $frame): Flow
	{
		$keeping = false;
		foreach ($this->callables === [] ? [] : $flow->buckets() as $bucket) {
			foreach ($flow->states($bucket) as $state) {
				$keeping = $keeping || $state->local(self::LATER, self::LATER) !== [];
			}
		}

		if (!$keeping) {
			return $flow;
		}

		$reason = sprintf('in a callback %s hands over or stores, which may run later', $frame->label());
		$activation = $frame->activation();
		$callee = new Variable(self::LATER);
		$site = $this->storeSites[self::LATER] ??= new FuncCall($callee);
		$out = new Flow();
		foreach ($flow->buckets() as $bucket) {
			foreach ($flow->states($bucket) as $state) {
				if ($state->local(self::LATER, self::LATER) === []) {
					$out->add($bucket, $state, $reason);

					continue;
				}

				$ran = [$state];
				for ($run = 0; $run < self::LATER_RUNS; $run++) {
					$running = [];
					foreach ($ran as $before) {
						$running[] = $before->withLocal(
							$activation,
							self::LATER,
							$before->local(self::LATER, self::LATER),
						);
					}

					$ran = $this->runCallableValue($callee, $site, [], false, $reason, $frame, $running)
						->states(Flow::NEXT);
					if (count($ran) === 1 && count($running) === 1 && $ran[0]->holdsTheSameAs($running[0])) {
						break;
					}
				}

				foreach ($ran as $after) {
					$out->add($bucket, $after->withLocal($activation, self::LATER, []), $reason);
				}
			}
		}

		return $out;
	}

	/**
	 * A callable value handed to code the trace does not read is handed as what it lets out of sight (`releasedBy()`):
	 * the arm at the call runs a body the trace reads.
	 *
	 * @param list<Expr> $handed
	 * @return array{list<Expr>, PathState, list<string>}
	 */
	private function releasedHanded(array $handed, Frame $frame, PathState $state): array
	{
		$released = [];
		$hidden = [];
		foreach ($handed as $expr) {
			$ids = Values::of($expr, $frame, $state, $this->hooks);
			$callables = $ids !== [];
			foreach ($ids as $id => $_) {
				$callables = $callables && ValueId::isCallable($id) && isset($this->callables[$id]);
			}

			if (!$callables) {
				$released[] = $expr;

				continue;
			}

			$held = [];
			foreach ($ids as $id => $_) {
				$held += $this->releasedBy($id, $state);
			}

			$name = "\0released:" . spl_object_id($expr);
			$hidden[] = $name;
			$state = $state->withLocal($frame->activation(), $name, $held);
			$released[] = new Variable($name, $expr->getAttributes());
		}

		return [$released, $state, $hidden];
	}

	/**
	 * @param Closure|ArrowFunction $closure
	 */
	private function readsBody($closure, string $file): bool
	{
		return $this->boundary->isFirstParty($file) && !$this->summaries->of($closure)->jumps();
	}

	/**
	 * What a created callable runs: a closure, a method of the traced object (`own`), a method of another object, a
	 * static method, or a function.
	 *
	 * @return CallableTarget|null null when it names nothing the trace can resolve
	 */
	private function creationTarget(Expr $created, Frame $creation, PathState $state, ?string $id): ?CallableTarget
	{
		if ($created instanceof Closure || $created instanceof ArrowFunction) {
			return CallableTarget::closure($created, $creation, $id);
		}

		if ($created instanceof FuncCall) {
			$function = $this->callees->functionOf($created);

			return $function === null ? null : CallableTarget::function($function->getName());
		}

		if ($created instanceof StaticCall) {
			return $created->class instanceof Name && $created->name instanceof Identifier
				? $this->classMethodTarget($created->class->toString(), $created->name->toString(), $creation)
				: null;
		}

		if ($created instanceof MethodCall) {
			$receiver = $created->var;
			$name = $created->name instanceof Identifier ? $created->name->toString() : null;
		} elseif ($created instanceof Array_) {
			$named = CallableCreation::methodArray($created);
			if ($named === null) {
				return null;
			}

			[$receiver, $name] = $named;
			if ($receiver instanceof ClassConstFetch) {
				return $receiver->class instanceof Name
					? $this->classMethodTarget($receiver->class->toString(), $name, $creation)
					: null;
			}

			if (
				$receiver instanceof New_
				&& $receiver->class instanceof Name
				&& $this->reflectionProvider->hasClass($receiver->class->toString())
			) {
				// a method of an object created there
				return CallableTarget::object(
					Values::of($receiver, $creation, $state, $this->hooks),
					$name,
					$this->reflectionProvider->getClass($receiver->class->toString()),
				);
			}
		} else {
			return null;
		}

		if ($name === null) {
			return null; // @codeCoverageIgnore malformed code: a nullsafe first-class callable is a compile error
		}

		if (self::isOwnReceiver($receiver, $creation)) {
			$ids = [ValueId::ENTRY => true];
		} else {
			$ids = $id === null
				? Values::of($receiver, $creation, $state, $this->hooks)
				: $state->field($id, self::BOUND);
		}

		if ($ids === [ValueId::ENTRY => true]) {
			$method = $this->calls->nativeMethodOn($this->entryClass, $name);

			return $method === null ? null : CallableTarget::own($method);
		}

		return CallableTarget::object(
			$ids,
			$name,
			$this->objectClass($ids) ?? $this->hooks->receiverClass($receiver, $creation),
		);
	}

	/**
	 * A method named on a class, `self`, `static` or `parent` of the body creating the callable: one of the traced
	 * object's class runs as its own call would, a static one of another object's class as itself.
	 */
	private function classMethodTarget(string $className, string $methodName, Frame $creation): ?CallableTarget
	{
		$lower = strtolower($className);
		$relative = in_array($lower, ['self', 'static', 'parent'], true);
		if ($relative && $creation->isFree()) {
			return null;
		}

		if ($lower === 'static') {
			$class = $creation->getEntryClass();
		} elseif ($lower === 'self') {
			$class = $creation->getLexicalClass();
		} elseif ($lower === 'parent') {
			$class = $creation->getLexicalClass()->getParentClass();
		} else {
			$class = $this->reflectionProvider->hasClass($className)
				? $this->reflectionProvider->getClass($className)
				: null;
		}

		$method = $class === null ? null : $this->calls->nativeMethodOn($class, $methodName);
		if ($class === null || $method === null) {
			return null;
		}

		if ($relative && !$creation->isForeign()) {
			return CallableTarget::own($method);
		}

		return $method->isStatic()
			? CallableTarget::staticMethod($method->getDeclaringClass()->getName(), $methodName)
			: null;
	}

	/**
	 * @param array<string, true> $ids
	 */
	private function objectClass(array $ids): ?ClassReflection
	{
		$allocated = null;
		foreach ($ids as $id => $_) {
			$class = ValueId::isAllocation($id) ? ValueId::allocatedClass($id) : null;
			if ($class === null || ($allocated !== null && $allocated !== $class)) {
				return null;
			}

			$allocated = $class;
		}

		return $allocated !== null && $this->reflectionProvider->hasClass($allocated)
			? $this->reflectionProvider->getClass($allocated)
			: null;
	}

	/**
	 * A callable value invoked or run where a call hands it over: invoked once (`$callback()`), a callable known to be the
	 * only one the value may be runs certainly, otherwise each one it may be runs as an arm the path may skip.
	 *
	 * @param array<Arg> $args
	 * @param list<PathState> $states
	 */
	private function runCallableValue(
		Expr $callee,
		CallLike $site,
		array $args,
		bool $invoked,
		string $reason,
		Frame $frame,
		array $states,
		?HandlerArguments $perHandler = null
	): Flow
	{
		$out = new Flow();
		foreach ($states as $state) {
			[$targets, $exhaustive] = $this->callableTargets($callee, $frame, $state);
			if ($invoked && $exhaustive && count($targets) === 1) {
				$out->absorb($this->runTarget($targets[0], $site, $args, $frame, [$state]), self::reasonFor($frame));

				continue;
			}

			$joined = Flow::of([$state]);
			foreach ($targets as $target) {
				$handed = $perHandler !== null && ($site instanceof MethodCall || $site instanceof NullsafeMethodCall)
					? $perHandler->of($target, $site, $frame) ?? $args
					: $args;
				$flow = $this->runTarget($target, $site, $handed, $frame, [$state]);
				foreach ($flow->buckets() as $bucket) {
					$joined->addAll(Flow::NEXT, self::runningOn($flow->states($bucket)), $reason);
				}
			}

			$ran = $joined->states(Flow::NEXT);
			if (!$invoked || $exhaustive) {
				$out->addAll(Flow::NEXT, $ran, $reason);

				continue;
			}

			$handed = [];
			foreach ($args as $arg) {
				$handed[] = $arg->value;
			}

			foreach (Values::of($callee, $frame, $state, $this->hooks) as $id => $_) {
				if (!ValueId::isCallable($id) || !isset($this->callables[$id])) {
					$handed[] = $callee;

					break;
				}
			}

			$out->absorb($this->opaque($site, OpaqueCall::UNRESOLVED, null, $handed, $frame, $ran), $reason);
		}

		return $out;
	}

	/**
	 * @param array<Arg> $args
	 * @param list<PathState> $states
	 */
	private function runTarget(CallableTarget $target, CallLike $site, array $args, Frame $frame, array $states): Flow
	{
		$key = spl_object_id($site) . "\0" . $target->key();
		foreach ($args as $arg) {
			$key .= "\0" . spl_object_id($arg);
		}

		$attributes = $site->getAttributes();
		$kind = $target->getKind();
		$closure = $target->getClosure();
		$creation = $target->getCreation();
		$method = $target->getMethod();

		if ($closure !== null && $creation !== null) {
			$call = $this->synthesized[$key] ??= new FuncCall(new Variable("\0callable"), $args, $attributes);
			$this->iteratedAs($site, $call);
			$flow = $this->runClosure($closure, $creation, $target->getId(), $call, $frame, $states);
		} elseif ($method !== null) {
			$call = $this->synthesized[$key] ??= new MethodCall(
				new Variable('this'),
				new Identifier($method->getName()),
				$args,
				$attributes,
			);
			assert($call instanceof MethodCall);
			$this->iteratedAs($site, $call);
			$flow = $this->dispatch($method, $call, $frame, $states, $this->entryClass, false, $call->var);
			if (!$frame->isForeign() && !$frame->isFree()) {
				$flow = $this->overridden($method, $this->entryClass, $call, $frame, $states, $flow);
			}
		} elseif ($kind === CallableTarget::OBJECT) {
			$hidden = "\0callee:" . spl_object_id($site);
			$call = $this->synthesized[$key] ??= new MethodCall(
				new Variable($hidden),
				new Identifier($target->getName()),
				$args,
				$attributes,
			);
			assert($call instanceof MethodCall);
			$this->iteratedAs($site, $call);
			$receiving = [];
			foreach ($states as $state) {
				$receiving[] = $state->withLocal($frame->activation(), $hidden, $target->getReceiver());
			}

			$flow = $this->objectCall($call, $target->getClass(), $frame, $receiving);
		} else {
			$call = $this->synthesized[$key] ??= $kind === CallableTarget::STATIC
				? new StaticCall(
					new FullyQualified($target->getClassName()),
					new Identifier($target->getName()),
					$args,
					$attributes,
				)
				: new FuncCall(new FullyQualified($target->getName()), $args, $attributes);
			assert($call instanceof StaticCall || $call instanceof FuncCall);
			$flow = $this->callSite(new CallSite($call, isset($this->iterated[spl_object_id($site)])), $frame, $states);
		}

		return $this->resultOf($flow, $call, $site, $frame);
	}

	private function iteratedAs(CallLike $site, CallLike $call): void
	{
		if (isset($this->iterated[spl_object_id($site)])) {
			$this->iterated[spl_object_id($call)] = true;
		}
	}

	/**
	 * @param list<PathState> $states
	 */
	private function objectCall(MethodCall $call, ?ClassReflection $class, Frame $frame, array $states): Flow
	{
		[$handing, $passing] = $this->handing($call, $frame, $states);
		$out = Flow::of($passing);
		if ($handing !== []) {
			$out->absorb($this->foreignCall($call, $frame, $handing, $class), self::reasonFor($frame));
		}

		return $out;
	}

	/**
	 * The flow with the value a synthesized call returns given to the call it stands for, the receiver it was handed
	 * through dropped.
	 */
	private function resultOf(Flow $flow, CallLike $synthesized, Expr $site, Frame $frame): Flow
	{
		$activation = $frame->activation();
		$hidden = "\0callee:" . spl_object_id($site);
		$out = new Flow();
		foreach ($flow->buckets() as $bucket) {
			foreach ($flow->states($bucket) as $state) {
				$returned = $state->local($activation, ValueId::result($synthesized));
				if ($returned !== []) {
					$state = $state->withLocal(
						$activation,
						ValueId::result($site),
						$state->local($activation, ValueId::result($site)) + $returned,
					)->withLocal($activation, ValueId::result($synthesized), []);
				}

				$out->add($bucket, $state->withLocal($activation, $hidden, []), '');
			}
		}

		return $out;
	}

	/**
	 * A closure value run by a call: what it captured by value where it was created, what it captures by reference as
	 * the creating frame holds it while that runs, its parameters bound to the call's arguments.
	 *
	 * @param Closure|ArrowFunction $closure
	 * @param list<PathState> $states
	 * @param array<string, array<string, true>> $held
	 */
	private function runClosure(
		$closure,
		Frame $creation,
		?string $id,
		CallLike $call,
		Frame $frame,
		array $states,
		array $held = []
	): Flow
	{
		$key = 'closure:' . spl_object_id($closure);
		if (in_array($key, $this->stack, true)) {
			return Flow::of($states);
		}

		if ($this->deferred($closure, $call)) {
			$held = [];
			foreach ($states as $state) {
				$ids = [];
				foreach (self::captures($closure) as $name => $byReference) {
					$ids += $id === null
						? $state->local($creation->activation(), $name)
						: $state->field($id, $byReference ? $name : Values::HELD . $name);
				}

				$held[] = $ids === [] ? $state : $this->hooks->escaped($ids, $frame, $state);
			}

			return Flow::of($held);
		}

		$closureFrame = new Frame(
			$creation->getEntryClass(),
			$creation->getLexicalClass(),
			'{closure}',
			$creation->getFile(),
			$key,
			$closure,
			$frame,
			$call,
			null,
			$creation->isForeign(),
		);
		$entering = $this->captured($closure, $id, $closureFrame, $creation, $states, $held);

		if ($this->summaries->of($closure)->jumps() || !$this->withinEntries()) {
			return Flow::of($this->unreadClosure($closureFrame, $entering));
		}

		$flow = $this->body(
			$closureFrame,
			$key,
			!$this->boundary->isFirstParty($creation->getFile()),
			$this->bound($closureFrame, $frame, null, $entering),
		);
		$flow = $this->capturedBack($closure, $id, $closureFrame, $creation, $flow);
		$out = self::returning($this->leaving($flow, $closureFrame, $frame, $call), self::reasonFor($closureFrame));

		return $this->unbound($out, $call, $closure, $frame);
	}

	/**
	 * The callables a call is handed as arguments may run there, later or never: each runs as an arm the path may skip.
	 *
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private function callableArms(CallLike $call, Frame $frame, array $states): array
	{
		if ($call->isPartialFunctionApplication()) {
			return $states;
		}

		$reason = sprintf('in a callback %s passes to a call, which may not run it', $frame->label());
		foreach ($call->getArgs() as $position => $arg) {
			$value = $arg->value;
			if ($arg->unpack || $value instanceof Closure || $value instanceof ArrowFunction) {
				continue;
			}

			if ($states !== [] && $this->rebinds($call, $arg, (int) $position, $frame, $states[0])) {
				$states = $this->rebound($value, $frame, $states);

				continue;
			}

			$callable = CallableCreation::creates($value);
			if (!$callable) {
				foreach ($states as $state) {
					foreach (Values::of($value, $frame, $state, $this->hooks) as $id => $_) {
						$callable = $callable || ValueId::isCallable($id);
					}
				}
			}

			if ($callable) {
				$states = $this->runCallableValue($value, $call, [], false, $reason, $frame, $states)
					->states(Flow::NEXT);
			}
		}

		return $states;
	}

}
