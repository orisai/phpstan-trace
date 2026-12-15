<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug;

use OriPhpstan\Trace\Compose\Flow;
use OriPhpstan\Trace\Compose\Frame;
use OriPhpstan\Trace\Compose\OpaqueCall;
use OriPhpstan\Trace\Compose\PathState;
use OriPhpstan\Trace\Compose\TerminatingOperations;
use OriPhpstan\Trace\Compose\TraceHooks;
use OriPhpstan\Trace\Compose\ValueId;
use OriPhpstan\Trace\Compose\Values;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use ReflectionMethod;
use RuntimeException;
use Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own\BoxBuilding;
use Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own\BoxContract;
use Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor\Box;
use function assert;
use function in_array;

/** A domain of boxes: a model fills a box from a source it does not read, a tag answers a method, a clone throws. */
final class BoxHooks implements TraceHooks, TerminatingOperations
{

	private ReflectionProvider $reflectionProvider;

	public function __construct(ReflectionProvider $reflectionProvider)
	{
		$this->reflectionProvider = $reflectionProvider;
	}

	public function leaf(Stmt $stmt, Frame $frame, PathState $state): PathState
	{
		return $state;
	}

	public function skipsCall(ReflectionMethod $target, Frame $frame): bool
	{
		return $target->getDeclaringClass()->getName() === Box::class && $target->getName() === 'skip';
	}

	public function models(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
	{
		return $target->getDeclaringClass()->getName() === Box::class && $target->getName() === 'fill';
	}

	public function boundaryCall(ReflectionMethod $target, $call, Frame $frame, PathState $state): array
	{
		if (!$call instanceof MethodCall || $target->getName() !== 'fill') {
			return [Flow::NEXT, $state];
		}

		$domain = $state->getDomain();
		assert($domain instanceof BoxState);

		return [
			Flow::NEXT,
			$state->withDomain($domain->withOpen(
				Values::of($call->var, $frame, $state, $this),
				'filled from a source the domain does not read',
			))->withLocal(
				$frame->activation(),
				ValueId::result($call),
				[ValueId::allocation(Box::class, 'filled', $call->getStartFilePos()) => true],
			),
			$state,
		];
	}

	public function undeclaredCall(ClassReflection $receiver, $call, Frame $frame, PathState $state): ?array
	{
		return $call->name instanceof Identifier && $call->name->toString() === 'undeclared'
			? [Flow::NEXT, $state]
			: null;
	}

	public function terminates(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
	{
		return false;
	}

	public function mayTerminate(string $methodName): bool
	{
		return false;
	}

	public function condition(Expr $condition, Frame $frame, PathState $state): ?bool
	{
		return null;
	}

	public function handsOver(CallLike $call, Frame $frame, PathState $state): bool
	{
		return !$call instanceof MethodCall || !$call->name instanceof Identifier || $call->name->toString() !== 'count';
	}

	public function value(Expr $expr, Frame $frame, PathState $state, ?string $assignedTo): array
	{
		if (!$expr instanceof PropertyFetch || !$expr->name instanceof Identifier) {
			return [];
		}

		if ($expr->name->toString() === 'shelf') {
			return ['box:shelf' => true];
		}

		return $expr->name->toString() === 'kept'
			? [ValueId::allocation(Box::class, 'kept', 0) => true, 'box:kept' => true]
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

	public function escaped(array $ids, Frame $frame, PathState $state): PathState
	{
		return $state;
	}

	public function exposed(array $ids, Stmt $stmt, Frame $frame, PathState $state): PathState
	{
		return $state;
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
		return $state;
	}

	public function receiverClass(Expr $receiver, Frame $frame): ?ClassReflection
	{
		if (
			($receiver instanceof Variable && $receiver->name === 'contract')
			|| ($receiver instanceof MethodCall && $receiver->name instanceof Identifier
				&& $receiver->name->toString() === 'pass')
		) {
			return $this->reflectionProvider->getClass(BoxContract::class);
		}

		return $receiver instanceof PropertyFetch ? $this->reflectionProvider->getClass(Box::class) : null;
	}

	public function eventHandlers($call, ClassReflection $receiver, Frame $frame): ?array
	{
		return null;
	}

	public function allocation(
		New_ $call,
		ClassReflection $class,
		string $id,
		Frame $frame,
		PathState $state
	): ?PathState
	{
		return $class->getName() === Box::class ? $state : null;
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
		return $target->getDeclaringClass()->getName() === BoxBuilding::class && $target->getName() === 'taped';
	}

	public function mayOverride(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
	{
		return in_array($target->getName(), ['wrap', 'handle'], true);
	}

	public function unreachable(array $stmts, Frame $frame, PathState $state): PathState
	{
		return $state;
	}

	public function throwsAt(Expr $operation, Frame $frame, PathState $state): ?array
	{
		return $operation instanceof Clone_ ? [RuntimeException::class] : null;
	}

}
