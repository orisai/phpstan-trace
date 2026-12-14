<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit;

use OriPhpstan\Trace\Compose\Frame;
use OriPhpstan\Trace\Compose\OpaqueCall;
use OriPhpstan\Trace\Compose\PathState;
use OriPhpstan\Trace\Facts\ThrownClass;
use OriPhpstan\Trace\Ir\Leaf;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Stmt;
use PhpParser\PrettyPrinter\Standard;
use PHPStan\Reflection\ClassReflection;
use ReflectionMethod;
use function assert;
use function get_class;
use function implode;
use function strpos;

/**
 * TracedValueHooks marking each assignment where the domain applies it: `<where>:<place> after <marks>`, where is
 * `leaf` (TraceHooks::leaf(), every assignment of Leaf::getAssignments()), `at` (PositionEffects::assigned()) or
 * `split` (PositionEffects::splitLeaf(), Leaf::getCompleted()), the marks those of mark() and the places applied
 * (`=<place>`) the path holds then; a place applied twice before its statement's leaf ended is marked `again:<place>`.
 * The hook calls are counted.
 */
trait AssignmentMarks
{

	private TracedValueHooks $inner;

	/** @var array<string, int> */
	private array $counts = [];

	public function __construct()
	{
		$this->inner = new TracedValueHooks();
	}

	/**
	 * @return array<string, int>
	 */
	public function getCounts(): array
	{
		return $this->counts;
	}

	public function leaf(Stmt $stmt, Frame $frame, PathState $state): PathState
	{
		$assignments = (new Leaf($stmt))->getAssignments();
		if ($assignments !== []) {
			$this->counted('leaf');
		}

		return $this->inner->leaf($stmt, $frame, self::ended($this->applied('leaf', $assignments, $state)));
	}

	private function counted(string $hook): void
	{
		$this->counts[$hook] = ($this->counts[$hook] ?? 0) + 1;
	}

	/**
	 * @param list<Assign|AssignRef|AssignOp> $assignments
	 */
	private function applied(string $where, array $assignments, PathState $state): PathState
	{
		foreach ($assignments as $assignment) {
			$domain = $state->getDomain();
			assert($domain instanceof MarkState);
			$place = (new Standard())->prettyPrintExpr($assignment->var);
			$marks = $domain->getMarks();
			$domain = $domain->with($where . ':' . $place . ' after ' . self::plain($domain))->with('=' . $place);
			if (isset($marks['pending:' . $place])) {
				$domain = $domain->with('again:' . $place);
			}

			$state = $state->withDomain($domain->with('pending:' . $place));
		}

		return $state;
	}

	private static function plain(MarkState $domain): string
	{
		$plain = [];
		foreach ($domain->getMarks() as $mark => $_) {
			if (strpos($mark, ':') === false) {
				$plain[] = $mark;
			}
		}

		return $plain === [] ? '-' : implode(' ', $plain);
	}

	private static function ended(PathState $state): PathState
	{
		$domain = $state->getDomain();
		assert($domain instanceof MarkState);
		$marks = [];
		foreach ($domain->getMarks() as $mark => $certainty) {
			if (strpos($mark, 'pending:') !== 0) {
				$marks[$mark] = $certainty;
			}
		}

		$class = get_class($domain);

		return $state->withDomain(new $class($marks));
	}

	public function skipsCall(ReflectionMethod $target, Frame $frame): bool
	{
		return $this->inner->skipsCall($target, $frame);
	}

	public function models(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
	{
		return $this->inner->models($target, $receiver, $frame);
	}

	public function value(Expr $expr, Frame $frame, PathState $state, ?string $assignedTo): array
	{
		return $this->inner->value($expr, $frame, $state, $assignedTo);
	}

	public function iterated(Expr $expr, Frame $frame, PathState $state): array
	{
		return $this->inner->iterated($expr, $frame, $state);
	}

	public function iteratedItems(Expr $expr, Frame $frame): ?array
	{
		return null;
	}

	public function handsOver(CallLike $call, Frame $frame, PathState $state): bool
	{
		return $this->inner->handsOver($call, $frame, $state);
	}

	public function escaped(array $ids, Frame $frame, PathState $state): PathState
	{
		return $this->inner->escaped($ids, $frame, $state);
	}

	public function exposed(array $ids, Stmt $stmt, Frame $frame, PathState $state): PathState
	{
		return $this->inner->exposed($ids, $stmt, $frame, $state);
	}

	public function callsBack(ReflectionMethod $target, $call, Frame $frame, PathState $state): array
	{
		return $this->inner->callsBack($target, $call, $frame, $state);
	}

	public function holdsFields(string $id): bool
	{
		return $this->inner->holdsFields($id);
	}

	public function opaqueCall(OpaqueCall $call, Frame $frame, PathState $state): PathState
	{
		return $this->inner->opaqueCall($call, $frame, $state);
	}

	public function receiverClass(Expr $receiver, Frame $frame): ?ClassReflection
	{
		return $this->inner->receiverClass($receiver, $frame);
	}

	public function eventHandlers($call, ClassReflection $receiver, Frame $frame): ?array
	{
		return $this->inner->eventHandlers($call, $receiver, $frame);
	}

	public function boundaryCall(ReflectionMethod $target, $call, Frame $frame, PathState $state): ?array
	{
		return $this->inner->boundaryCall($target, $call, $frame, $state);
	}

	public function undeclaredCall(ClassReflection $receiver, $call, Frame $frame, PathState $state): ?array
	{
		return $this->inner->undeclaredCall($receiver, $call, $frame, $state);
	}

	public function mayTerminate(string $methodName): bool
	{
		return $this->inner->mayTerminate($methodName);
	}

	public function terminates(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
	{
		return $this->inner->terminates($target, $receiver, $frame);
	}

	/**
	 * @return non-empty-list<string|ThrownClass>|null
	 */
	public function throwsAt(Expr $operation, Frame $frame, PathState $state): ?array
	{
		return $this->inner->throwsAt($operation, $frame, $state);
	}

	public function condition(Expr $condition, Frame $frame, PathState $state): ?bool
	{
		return $this->inner->condition($condition, $frame, $state);
	}

	public function assume(Expr $condition, bool $outcome, Frame $frame, PathState $state): ?PathState
	{
		return $this->inner->assume($condition, $outcome, $frame, $state);
	}

	public function allocation(
		New_ $call,
		ClassReflection $class,
		string $id,
		Frame $frame,
		PathState $state
	): ?PathState
	{
		return $this->inner->allocation($call, $class, $id, $frame, $state);
	}

	public function magicAccessor(ClassReflection $class, string $property, bool $write): ?string
	{
		return $this->inner->magicAccessor($class, $property, $write);
	}

	public function beforeCall(CallLike $call, Frame $frame, PathState $state): PathState
	{
		return $this->inner->beforeCall($call, $frame, $state);
	}

	public function replaces(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
	{
		return $this->inner->replaces($target, $receiver, $frame);
	}

	public function mayOverride(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
	{
		return $this->inner->mayOverride($target, $receiver, $frame);
	}

	/**
	 * @param list<Stmt> $stmts
	 */
	public function unreachable(array $stmts, Frame $frame, PathState $state): PathState
	{
		return $this->inner->unreachable($stmts, $frame, $state);
	}

}
