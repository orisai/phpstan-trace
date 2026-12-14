<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Stmt;
use PHPStan\Reflection\ClassReflection;
use ReflectionMethod;

/** What the extensions of the core - a domain and a model of a framework - add to plain control flow. */
interface TraceHooks
{

	public function leaf(Stmt $stmt, Frame $frame, PathState $state): PathState;

	/** Whether the call's effects are accounted for apart, so the composer neither enters nor models it. */
	public function skipsCall(ReflectionMethod $target, Frame $frame): bool;

	/**
	 * Whether a tested model answers for the method run on an object of the receiver's class, in place of following a
	 * body outside the first-party paths (boundaryCall() gives its effect); asked for a method without a body too.
	 */
	public function models(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool;

	/**
	 * A call the composer does not enter.
	 *
	 * @param MethodCall|NullsafeMethodCall|StaticCall $call
	 * @return array{0: string, 1: PathState, 2?: PathState}|null the flow bucket the path leaves by and the path; null
	 *     when the call has no modelled effect
	 */
	public function boundaryCall(ReflectionMethod $target, $call, Frame $frame, PathState $state): ?array;

	/**
	 * A call of a method the receiver's class does not declare (one `__call()` answers, an extension method), as
	 * boundaryCall() answers a modelled one.
	 *
	 * @param MethodCall|NullsafeMethodCall $call
	 * @return array{0: string, 1: PathState, 2?: PathState}|null null leaves it an opaque call
	 */
	public function undeclaredCall(ClassReflection $receiver, $call, Frame $frame, PathState $state): ?array;

	/**
	 * Whether a call on the receiver never returns although its declaration does not say so (PHPStan's
	 * earlyTerminatingMethodCalls); the body is still read first.
	 */
	public function terminates(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool;

	/**
	 * Whether a method of that name may be one terminates() answers true for.
	 *
	 * @return bool false spares resolving a call of it on an object the trace hands nothing
	 */
	public function mayTerminate(string $methodName): bool;

	/**
	 * Whether a branch condition holds on a path.
	 *
	 * @return bool|null null when the path does not decide it
	 */
	public function condition(Expr $condition, Frame $frame, PathState $state): ?bool;

	/**
	 * Whether the call hands a value the domain traces over on the path: as its receiver, as an argument, nested in
	 * one, or captured by reference by a closure it is passed. Only then is a body of another object followed.
	 */
	public function handsOver(CallLike $call, Frame $frame, PathState $state): bool;

	/**
	 * The objects of the domain an expression the core does not read may evaluate to on the path (`Values`): a
	 * property, a call nothing entered, an object created in place; never asked for a value that cannot be an object.
	 *
	 * @param string|null $assignedTo the local the expression is assigned to
	 * @return array<string, true>
	 */
	public function value(Expr $expr, Frame $frame, PathState $state, ?string $assignedTo): array;

	/**
	 * The objects of the domain a foreach over the expression yields on the path, for an expression whose elements the
	 * core does not keep (anything but a property or an array literal).
	 *
	 * @return array<string, true>
	 */
	public function iterated(Expr $expr, Frame $frame, PathState $state): array;

	/**
	 * The items, key and value in order, of each array a foreach over the expression may iterate wherever it runs.
	 *
	 * @return list<list<array{Expr, Expr|null}>>|null literal keys, values the same anywhere or null
	 */
	public function iteratedItems(Expr $expr, Frame $frame): ?array;

	/**
	 * Objects holding a traced value that leave the trace's sight - returned to a caller it does not read, handed to
	 * a modelled call - with every object they reach.
	 *
	 * @param array<string, true> $ids
	 */
	public function escaped(array $ids, Frame $frame, PathState $state): PathState;

	/**
	 * Objects a statement hands to code reaching the body's scope (`ScopeAccess`): an included file or evaluated code,
	 * `extract()`, `compact()`, a variable variable.
	 *
	 * @param array<string, true> $ids
	 */
	public function exposed(array $ids, Stmt $stmt, Frame $frame, PathState $state): PathState;

	/**
	 * The calls a modelled method makes on the path that the trace follows before the method's own effect.
	 *
	 * @param MethodCall|NullsafeMethodCall|StaticCall $call
	 * @return list<array{0: Expr, 1: string, 2?: list<Expr>, 3?: bool}> the receiver, the method name, the arguments
	 *     (none when left out) and whether what the call returns is the modelled call's value; a `new` as the receiver
	 *     with an empty name is a construction the method performs, run as a `new` written there, the same node for the
	 *     same call
	 */
	public function callsBack(ReflectionMethod $target, $call, Frame $frame, PathState $state): array;

	/**
	 * Whether the trace keeps the fields of an object the domain names (not the core's) as it keeps an allocation's: a
	 * value stored into one of them is read back from it.
	 */
	public function holdsFields(string $id): bool;

	/** A call whose body is not read: what it is handed may have changed in any way. */
	public function opaqueCall(OpaqueCall $call, Frame $frame, PathState $state): PathState;

	/**
	 * The class of a receiver other than $this, self, static or parent, typed without a scope.
	 *
	 * @return ClassReflection|null null when the domain cannot type it
	 */
	public function receiverClass(Expr $receiver, Frame $frame): ?ClassReflection;

	/**
	 * The handlers known of an event property of the receiver, which a call naming no method runs.
	 *
	 * @param MethodCall|NullsafeMethodCall $call
	 * @return list<array{0: Expr, 1: Frame, 2?: array<string, array<string, true>>}>|null each callable (a closure, a
	 *     first-class callable, a callable array) with the frame it is written in and, for a frame the trace is not
	 *     running, what its variables hold (the object a handler another class appends was appended to); null when the
	 *     call is no event
	 */
	public function eventHandlers($call, ClassReflection $receiver, Frame $frame): ?array;

	/**
	 * An object of the domain created by a `new`, whether or not a traced value is handed to its constructor.
	 *
	 * @return PathState|null the path with the domain's state for the new object; null when the domain does not follow
	 *     objects of the class
	 */
	public function allocation(
		New_ $call,
		ClassReflection $class,
		string $id,
		Frame $frame,
		PathState $state
	): ?PathState;

	/**
	 * The method `__get()` (a read) or `__set()` (a write, handed the value) of the class runs for a property it does not
	 * declare.
	 *
	 * @return string|null null when the domain does not know it, and for `__get()`/`__set()` themselves
	 */
	public function magicAccessor(ClassReflection $class, string $property, bool $write): ?string;

	/** A path reaching a call, before the call runs. */
	public function beforeCall(CallLike $call, Frame $frame, PathState $state): PathState;

	/**
	 * Whether the hooks answer a first-party method in place of its body: a declarative tag written on it wins over
	 * what the body does (`@form-adds`, `@form-replicator`), and boundaryCall() answers the call.
	 */
	public function replaces(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool;

	/**
	 * Whether a call resolving to the method may run an override the trace does not read, the receiver being possibly
	 * of a subclass: the call is then followed and is also an opaque call.
	 */
	public function mayOverride(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool;

	/**
	 * The statements of a running body no path reaches, every path entering it having left before them (a return, a
	 * throw, a terminating call), handed to each path that left the body.
	 *
	 * @param list<Stmt> $stmts
	 */
	public function unreachable(array $stmts, Frame $frame, PathState $state): PathState;

}
