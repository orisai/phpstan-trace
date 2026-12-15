<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Debug;

use OriPhpstan\Trace\Compose\Frame;
use OriPhpstan\Trace\Compose\OpaqueCall;
use OriPhpstan\Trace\Compose\PathState;
use OriPhpstan\Trace\Compose\TraceHooks;
use PhpParser\Node as AstNode;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Stmt;
use PHPStan\Reflection\ClassReflection;
use ReflectionMethod;
use function array_diff;

/**
 * A domain's hooks answering a trace recorded for dumpTrace(): each answer is the domain's, the recording is told what
 * it was and where the domain's answer for an object opened.
 *
 * @internal
 */
final class RecordedHooks implements TraceHooks
{

	private TraceHooks $hooks;

	private TraceRecording $recording;

	private TraceDomain $domain;

	/** @var array<string, true> */
	private array $replaced = [];

	public function __construct(TraceHooks $hooks, TraceRecording $recording, TraceDomain $domain)
	{
		$this->hooks = $hooks;
		$this->recording = $recording;
		$this->domain = $domain;
		$recording->runBy($domain, $this);
	}

	public function leaf(Stmt $stmt, Frame $frame, PathState $state): PathState
	{
		$after = $this->hooks->leaf($stmt, $frame, $state);

		return $this->recording->leaf($stmt, $frame, $this->opened($state, $after, $frame, $stmt));
	}

	public function skipsCall(ReflectionMethod $target, Frame $frame): bool
	{
		$skips = $this->hooks->skipsCall($target, $frame);
		if ($skips) {
			$this->recording->resolved(
				$this->recording->getCurrent(),
				'not entered, the domain accounts for it apart: ' . self::method($target) . '()',
				$target,
			);
		}

		return $skips;
	}

	public function models(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
	{
		return $this->hooks->models($target, $receiver, $frame);
	}

	public function boundaryCall(ReflectionMethod $target, $call, Frame $frame, PathState $state): ?array
	{
		$answer = $this->hooks->boundaryCall($target, $call, $frame, $state);
		$method = self::method($target);
		$this->recording->resolved(
			$call,
			(isset($this->replaced[$method])
				? 'answered by a tag of '
				: ($answer === null ? 'modelled, no effect: ' : 'modelled by the domain: ')) . $method . '()',
			$target,
		);

		return $answer === null ? null : $this->answered($answer, $state, $frame, $call);
	}

	public function undeclaredCall(ClassReflection $receiver, $call, Frame $frame, PathState $state): ?array
	{
		$answer = $this->hooks->undeclaredCall($receiver, $call, $frame, $state);
		if ($answer !== null) {
			$this->recording->resolved(
				$call,
				'answered by the domain, undeclared by ' . $receiver->getName(),
				null,
			);
		}

		return $answer === null ? null : $this->answered($answer, $state, $frame, $call);
	}

	public function terminates(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
	{
		return $this->hooks->terminates($target, $receiver, $frame);
	}

	public function mayTerminate(string $methodName): bool
	{
		return $this->hooks->mayTerminate($methodName);
	}

	public function condition(Expr $condition, Frame $frame, PathState $state): ?bool
	{
		return $this->hooks->condition($condition, $frame, $state);
	}

	public function handsOver(CallLike $call, Frame $frame, PathState $state): bool
	{
		return $this->hooks->handsOver($call, $frame, $state);
	}

	public function value(Expr $expr, Frame $frame, PathState $state, ?string $assignedTo): array
	{
		$ids = $this->hooks->value($expr, $frame, $state, $assignedTo);
		$this->recording->named($expr, $frame, $ids);

		return $ids;
	}

	public function iterated(Expr $expr, Frame $frame, PathState $state): array
	{
		return $this->hooks->iterated($expr, $frame, $state);
	}

	public function iteratedItems(Expr $expr, Frame $frame): ?array
	{
		return $this->hooks->iteratedItems($expr, $frame);
	}

	public function escaped(array $ids, Frame $frame, PathState $state): PathState
	{
		$after = $this->hooks->escaped($ids, $frame, $state);

		return $this->recording->escaped($ids, $frame, $this->opened($state, $after, $frame, null));
	}

	public function exposed(array $ids, Stmt $stmt, Frame $frame, PathState $state): PathState
	{
		$after = $this->hooks->exposed($ids, $stmt, $frame, $state);

		return $this->recording->exposed($ids, $stmt, $frame, $this->opened($state, $after, $frame, $stmt));
	}

	public function callsBack(ReflectionMethod $target, $call, Frame $frame, PathState $state): array
	{
		return $this->hooks->callsBack($target, $call, $frame, $state);
	}

	public function holdsFields(string $id): bool
	{
		return $this->hooks->holdsFields($id);
	}

	public function opaqueCall(OpaqueCall $call, Frame $frame, PathState $state): PathState
	{
		$after = $this->hooks->opaqueCall($call, $frame, $state);

		return $this->recording->opaqueCall($call, $frame, $this->opened($state, $after, $frame, $call->getCall()));
	}

	public function receiverClass(Expr $receiver, Frame $frame): ?ClassReflection
	{
		return $this->hooks->receiverClass($receiver, $frame);
	}

	public function eventHandlers($call, ClassReflection $receiver, Frame $frame): ?array
	{
		return $this->hooks->eventHandlers($call, $receiver, $frame);
	}

	public function allocation(
		New_ $call,
		ClassReflection $class,
		string $id,
		Frame $frame,
		PathState $state
	): ?PathState
	{
		$after = $this->hooks->allocation($call, $class, $id, $frame, $state);
		$this->recording->allocation($call, $class, $id, $frame, $state);

		return $after === null ? null : $this->opened($state, $after, $frame, $call);
	}

	public function magicAccessor(ClassReflection $class, string $property, bool $write): ?string
	{
		return $this->hooks->magicAccessor($class, $property, $write);
	}

	public function beforeCall(CallLike $call, Frame $frame, PathState $state): PathState
	{
		$after = $this->hooks->beforeCall($call, $frame, $state);

		return $this->recording->beforeCall($call, $frame, $this->opened($state, $after, $frame, $call));
	}

	public function replaces(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
	{
		$replaces = $this->hooks->replaces($target, $receiver, $frame);
		if ($replaces) {
			$this->replaced[self::method($target)] = true;
		}

		return $replaces;
	}

	public function mayOverride(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
	{
		return $this->hooks->mayOverride($target, $receiver, $frame);
	}

	public function unreachable(array $stmts, Frame $frame, PathState $state): PathState
	{
		return $this->opened($state, $this->hooks->unreachable($stmts, $frame, $state), $frame, null);
	}

	/**
	 * @param array{0: string, 1: PathState, 2?: PathState} $answer
	 * @return array{0: string, 1: PathState, 2?: PathState}
	 */
	private function answered(array $answer, PathState $state, Frame $frame, CallLike $call): array
	{
		$this->recording->answered($call, $frame, $answer[1]);
		$answer[1] = $this->opened($state, $answer[1], $frame, $call);
		if (isset($answer[2])) {
			$answer[2] = $this->opened($state, $answer[2], $frame, $call);
		}

		return $answer;
	}

	private static function method(ReflectionMethod $target): string
	{
		return $target->getDeclaringClass()->getName() . '::' . $target->getName();
	}

	private function opened(PathState $before, PathState $after, Frame $frame, ?AstNode $node): PathState
	{
		if ($before->getDomain() === $after->getDomain()) {
			return $after;
		}

		$was = $this->domain->openReasons($before->getDomain());
		foreach ($this->domain->openReasons($after->getDomain()) as $id => $reasons) {
			foreach (array_diff($reasons, $was[$id] ?? []) as $reason) {
				$after = $this->recording->opened($id, $reason, $frame, $node, $after);
			}
		}

		return $after;
	}

}
