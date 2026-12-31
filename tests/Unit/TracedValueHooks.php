<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit;

use Closure;
use LogicException;
use OriPhpstan\Trace\Compose\ConditionOutcomes;
use OriPhpstan\Trace\Compose\Frame;
use OriPhpstan\Trace\Compose\OpaqueCall;
use OriPhpstan\Trace\Compose\PathState;
use OriPhpstan\Trace\Compose\TerminatingOperations;
use OriPhpstan\Trace\Compose\TraceHooks;
use OriPhpstan\Trace\Compose\ValueId;
use OriPhpstan\Trace\Compose\Values;
use OriPhpstan\Trace\Facts\ThrownClass;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Expression;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;
use PHPStan\Reflection\ClassReflection;
use ReflectionMethod;
use RuntimeException;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\EventHolder;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\Traced;
use function array_keys;
use function array_unique;
use function array_values;
use function assert;
use function implode;
use function is_string;
use function sort;
use function strrpos;
use function strtolower;
use function substr;

/**
 * The test domain tracing `new Traced()` objects: `mark('name', $value)` records the mark with the objects the value may
 * be, and a call handed a traced value is followed.
 *
 * @phpstan-type Handlers list<array{0: Expr, 1: Frame, 2?: array<string, array<string, true>>}>
 */
final class TracedValueHooks implements TraceHooks, TerminatingOperations, ConditionOutcomes
{

	/** How many times the class of a receiver was asked for. */
	public int $receiverAsks = 0;

	/** @var array<string, ClassReflection> */
	private array $receivers;

	/** @var (Closure(MethodCall|NullsafeMethodCall, ClassReflection, Frame): (Handlers|null))|null */
	private ?Closure $eventHandlers;

	/**
	 * A receiver named by a key (a local or a property of that name) is an object of the class.
	 *
	 * @param array<string, ClassReflection> $receivers
	 * @param (Closure(MethodCall|NullsafeMethodCall, ClassReflection, Frame): (Handlers|null))|null $eventHandlers
	 *     the handlers of an event; null: a call on an EventHolder names an event with no handlers known, any other is
	 *     no event
	 */
	public function __construct(array $receivers = [], ?Closure $eventHandlers = null)
	{
		$this->receivers = $receivers;
		$this->eventHandlers = $eventHandlers;
	}

	public function leaf(Stmt $stmt, Frame $frame, PathState $state): PathState
	{
		if (!$stmt instanceof Expression) {
			return $state;
		}

		$expr = $stmt->expr instanceof Coalesce ? $stmt->expr->left : $stmt->expr;
		if (
			!$expr instanceof FuncCall
			|| !$expr->name instanceof Name
			|| $expr->name->toString() !== 'mark'
			|| !($expr->args[0] ?? null) instanceof Arg
			|| !$expr->args[0]->value instanceof String_
		) {
			return $state;
		}

		$mark = $expr->args[0]->value->value;
		$held = $expr->args[1] ?? null;
		if ($held instanceof Arg) {
			$mark .= ':' . self::described(Values::of($held->value, $frame, $state, $this));
		}

		return self::marked($state, $mark);
	}

	public function skipsCall(ReflectionMethod $target, Frame $frame): bool
	{
		return false;
	}

	public function models(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
	{
		return false;
	}

	public function value(Expr $expr, Frame $frame, PathState $state, ?string $assignedTo): array
	{
		if (
			$expr instanceof PropertyFetch
			&& $expr->var instanceof Variable
			&& $expr->var->name === 'this'
			&& $expr->name instanceof Identifier
			&& $expr->name->toString() === 'named'
		) {
			return ['N' => true];
		}

		return $expr instanceof New_ && $expr->class instanceof Name && $expr->class->toString() === Traced::class
			? ['T' => true]
			: [];
	}

	public function iterated(Expr $expr, Frame $frame, PathState $state): array
	{
		return [];
	}

	public function iteratedItems(Expr $expr, Frame $frame): ?array
	{
		return null;
	}

	public function handsOver(CallLike $call, Frame $frame, PathState $state): bool
	{
		if (
			($call instanceof MethodCall || $call instanceof NullsafeMethodCall)
			&& Values::reachable(Values::of($call->var, $frame, $state, $this), $state) !== []
		) {
			return true;
		}

		if (
			$call->isFirstClassCallable()
			|| ($call instanceof FuncCall && $call->name instanceof Name && $call->name->toString() === 'mark')
		) {
			return false;
		}

		foreach ($call->getArgs() as $arg) {
			if (Values::reachable(Values::of($arg->value, $frame, $state, $this), $state) !== []) {
				return true;
			}
		}

		return false;
	}

	public function escaped(array $ids, Frame $frame, PathState $state): PathState
	{
		return self::marked($state, 'escaped:' . self::described(Values::reachable($ids, $state)));
	}

	public function exposed(array $ids, Stmt $stmt, Frame $frame, PathState $state): PathState
	{
		return self::marked($state, 'exposed:' . self::described(Values::reachable($ids, $state)));
	}

	public function callsBack(ReflectionMethod $target, $call, Frame $frame, PathState $state): array
	{
		return [];
	}

	public function holdsFields(string $id): bool
	{
		return false;
	}

	public function opaqueCall(OpaqueCall $call, Frame $frame, PathState $state): PathState
	{
		$ids = [];
		foreach ($call->getHanded() as $expr) {
			$ids += Values::of($expr, $frame, $state, $this);
		}

		return self::marked(
			$state,
			'opaque:' . $call->getReason() . ':' . ($call->getCallee() ?? '?') . ':'
				. self::described(Values::reachable($ids, $state)),
		);
	}

	public function receiverClass(Expr $receiver, Frame $frame): ?ClassReflection
	{
		$this->receiverAsks++;
		$name = $receiver instanceof Variable || $receiver instanceof PropertyFetch ? $receiver->name : null;

		return $name instanceof Identifier || is_string($name) ? $this->receivers[(string) $name] ?? null : null;
	}

	public function eventHandlers($call, ClassReflection $receiver, Frame $frame): ?array
	{
		if ($this->eventHandlers !== null) {
			return ($this->eventHandlers)($call, $receiver, $frame);
		}

		return $receiver->getName() === EventHolder::class ? [] : null;
	}

	public function boundaryCall(ReflectionMethod $target, $call, Frame $frame, PathState $state): ?array
	{
		return null;
	}

	public function undeclaredCall(ClassReflection $receiver, $call, Frame $frame, PathState $state): ?array
	{
		return null;
	}

	public function mayTerminate(string $methodName): bool
	{
		return false;
	}

	public function terminates(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
	{
		return false;
	}

	/**
	 * @return non-empty-list<string|ThrownClass>|null
	 */
	public function throwsAt(Expr $operation, Frame $frame, PathState $state): ?array
	{
		if (
			$operation instanceof Include_
			&& $operation->expr instanceof Concat
			&& $operation->expr->right instanceof String_
			&& $operation->expr->right->value === '/throwing.php'
		) {
			return [LogicException::class];
		}

		if (!$operation instanceof Clone_ || !$operation->expr instanceof Variable) {
			return null;
		}

		if ($operation->expr->name === 'afterFirst') {
			$domain = $state->getDomain();
			assert($domain instanceof MarkState);

			return ($domain->getMarks()['first'] ?? null) === 'always' ? [LogicException::class] : null;
		}

		if ($operation->expr->name === 'twoWays') {
			return [LogicException::class, RuntimeException::class];
		}

		if ($operation->expr->name === 'logicOrSubclass') {
			return [ThrownClass::orSubclass(LogicException::class)];
		}

		return $operation->expr->name === 'unclonable' ? [LogicException::class] : null;
	}

	public function condition(Expr $condition, Frame $frame, PathState $state): ?bool
	{
		return $condition instanceof ConstFetch ? strtolower($condition->name->toString()) === 'true' : null;
	}

	public function assume(Expr $condition, bool $outcome, Frame $frame, PathState $state): ?PathState
	{
		$known = (new NodeFinder())->findFirst(
			$condition,
			static fn (Node $node): bool => ($node instanceof FuncCall
					&& $node->name instanceof Name
					&& $node->name->toString() === 'known')
				|| ($node instanceof PropertyFetch && $node->name instanceof Identifier && $node->name->name === 'known')
				|| ($node instanceof Variable && $node->name === 'known'),
		);
		if ($known === null) {
			return $state;
		}

		$printed = (new Standard())->prettyPrintExpr($condition);
		$domain = $state->getDomain();
		assert($domain instanceof MarkState);
		if (($domain->getMarks()[$printed . '=' . ($outcome ? 'false' : 'true')] ?? null) === 'always') {
			return null;
		}

		return self::marked($state, $printed . '=' . ($outcome ? 'true' : 'false'));
	}

	public function allocation(
		New_ $call,
		ClassReflection $class,
		string $id,
		Frame $frame,
		PathState $state
	): ?PathState
	{
		return $class->getName() === EventHolder::class ? $state : null;
	}

	public function magicAccessor(ClassReflection $class, string $property, bool $write): ?string
	{
		return null;
	}

	public function beforeCall(CallLike $call, Frame $frame, PathState $state): PathState
	{
		return $state;
	}

	public function replaces(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
	{
		return false;
	}

	public function mayOverride(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
	{
		return false;
	}

	/**
	 * @param array<string, true> $ids
	 */
	private static function described(array $ids): string
	{
		$names = [];
		foreach (array_keys($ids) as $id) {
			if (ValueId::isAllocation($id)) {
				$names[] = 'new:' . substr(
					ValueId::allocatedClass($id),
					(int) strrpos(ValueId::allocatedClass($id), '\\') + 1,
				);
			} elseif (ValueId::isCallable($id)) {
				$names[] = 'fn';
			} else {
				$names[] = $id;
			}
		}

		$names = array_values(array_unique($names));
		sort($names);

		return implode(',', $names);
	}

	private static function marked(PathState $state, string $mark): PathState
	{
		$domain = $state->getDomain();
		assert($domain instanceof MarkState);

		return $state->withDomain($domain->with($mark));
	}

	/**
	 * @param list<Stmt> $stmts
	 */
	public function unreachable(array $stmts, Frame $frame, PathState $state): PathState
	{
		return $state;
	}

}
