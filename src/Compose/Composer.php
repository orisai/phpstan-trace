<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

use OriPhpstan\Trace\Dispatch\ArgumentPassing;
use OriPhpstan\Trace\Dispatch\CallResolver;
use OriPhpstan\Trace\Facts\PhpstanCatchResolver;
use OriPhpstan\Trace\Facts\Selection;
use OriPhpstan\Trace\Facts\ThrownClass;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Hierarchy\ClassHierarchyValueExtension;
use OriPhpstan\Trace\Hierarchy\Finality;
use OriPhpstan\Trace\Includes\IncludeAnswer;
use OriPhpstan\Trace\Includes\IncludeReach;
use OriPhpstan\Trace\Ir\Assignment;
use OriPhpstan\Trace\Ir\Branch;
use OriPhpstan\Trace\Ir\CallSite;
use OriPhpstan\Trace\Ir\Jump;
use OriPhpstan\Trace\Ir\Leaf;
use OriPhpstan\Trace\Ir\Loop;
use OriPhpstan\Trace\Ir\MagicCall;
use OriPhpstan\Trace\Ir\Node;
use OriPhpstan\Trace\Ir\Operation;
use OriPhpstan\Trace\Ir\PropertyAccess;
use OriPhpstan\Trace\Ir\TryNode;
use OriPhpstan\Trace\Ir\Unrolling;
use OriPhpstan\Trace\Model\ModelVocabulary;
use OriPhpstan\Trace\Summary\BodyNodes;
use OriPhpstan\Trace\Summary\MethodSummaries;
use OriPhpstan\Trace\Summary\MethodSummary;
use OriPhpstan\Trace\Summary\ScopeAccess;
use OriPhpstan\Trace\VendorBoundary;
use PhpParser\Node as AstNode;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\NeverType;
use PHPStan\Type\TypeCombinator;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;
use stdClass;
use function array_intersect_key;
use function array_key_exists;
use function array_pop;
use function array_slice;
use function array_values;
use function assert;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function ltrim;
use function max;
use function spl_object_id;
use function sprintf;
use function strlen;
use function strncmp;
use function strtolower;
use function substr;

/**
 * Runs summarised programs for one class over a set of paths, entering, modelling or following each call or leaving it
 * opaque; paths forking on the path variables stay apart, the rest join at the end of every branch, loop and try.
 */
final class Composer
{

	use CallableComposition;

	private const MAX_DEPTH = 64;

	/** Vendor bodies nested in one another, and vendor bodies entered in one trace: past either, a call is opaque. */
	public const MAX_VENDOR_DEPTH = 8;

	public const MAX_VENDOR_ENTRIES = 512;

	/**
	 * The bodies one trace enters, closures included: past it the trace is spent, every further call is opaque and the
	 * hooks hear why (BudgetListener).
	 */
	public const MAX_BODY_ENTRIES = 4_096;

	/** The implementations of an abstract method a call joins in a closed project: past it the call is not joined. */
	public const MAX_IMPLEMENTATIONS = 16;

	private const REFLECTION_WRITES = [
		'setvalue',
		'setstaticpropertyvalue',
		'setrawvalue',
		'invoke',
		'invokeargs',
		'newinstance',
		'newinstanceargs',
		'newlazyghost',
		'newlazyproxy',
		'getclosure',
	];

	/** PHPStan's functions for its own tests and dumpTrace(), which run nothing, found or not. */
	private const ANALYSIS_ONLY_FUNCTIONS = [
		'phpstan\\dumptype',
		'phpstan\\dumpnativetype',
		'phpstan\\dumpphpdoctype',
		'phpstan\\testing\\asserttype',
		'phpstan\\testing\\assertnativetype',
		'phpstan\\testing\\assertsupertype',
		'phpstan\\testing\\assertvariablecertainty',
		'oriphpstan\\trace\\testing\\dumptrace',
	];

	private const BREAK_PREFIX = 'break:';

	private const CONTINUE_PREFIX = 'continue:';

	private const BOUND = Values::HELD . 'bound';

	/** The hidden local saying a closure was created before its statement or call completes. */
	private const CREATED = "\0created:";

	private const BY_REFERENCE = "\0byReference";

	/** The class a path leaving by a throw throws, when it is known (ThrownClass::key()). */
	private const THROWN = "\0thrown";

	/** The magic method a property access runs where the class does not declare the property. */
	private const MAGIC_ACCESSES = [
		PropertyAccess::READ => '__get',
		PropertyAccess::WRITE => '__set',
		PropertyAccess::ISSET => '__isset',
		PropertyAccess::READ_SET => '__get',
		PropertyAccess::UNSET => '__unset',
	];

	/** A path leaving by a throw of a position that may throw, not by a throw of the code (throwingAt()). */
	private const IMPLICIT = "\0implicit";

	private ReflectionProvider $reflectionProvider;

	private ArgumentPassing $arguments;

	private PhpstanCatchResolver $catchResolver;

	private MethodSummaries $summaries;

	private CallResolver $calls;

	private VendorBoundary $boundary;

	private TraceHooks $hooks;

	/** The hooks the composer was built with: what they implement beyond TraceHooks is asked of them. */
	private TraceHooks $domain;

	private ?AssumedOutcomes $outcomes;

	private ?PositionEffects $positions;

	private ClassReflection $entryClass;

	/** @var list<string> */
	private array $stack = [];

	/** @var list<bool> */
	private array $vendorStack = [];

	private int $vendorEntries = 0;

	private int $bodiesEntered = 0;

	private int $bodyEntries = 0;

	private ?string $spent = null;

	/** @var array<string, true> */
	private array $entered = [];

	/** @var array<string, true> */
	private array $called = [];

	/** @var array<string, true> */
	private array $readFiles = [];

	/** @var array<string, bool> */
	private array $never = [];

	/** @var array<string, int> */
	private array $live = [];

	/** @var array<string, MethodCall|New_> */
	private array $callbacks = [];

	/** @var array<int, true> */
	private array $callbackCalls = [];

	/** @var array<string, bool> */
	private array $neverReturning = [];

	/** @var array<string, array{array<string, array<string, true>>, list<array{string, int, array<string, true>}>}> */
	private array $environments = [];

	/** @var array<string, int> */
	private array $catching = [];

	/** @var int the tries and finally blocks open in every activation: a position of a body entered inside a caller's try throws to it */
	private int $open = 0;

	/** @var array<string, MethodCall> */
	private array $hookCalls = [];

	/** @var array<int, true> */
	private array $iterated = [];

	/** @var array<int, int> */
	private array $scopeAccess = [];

	/** @var array<int, list<Expr>> */
	private array $terminable = [];

	/** @var array<int, IncludeReach> */
	private array $includeReaches = [];

	/** @var array<string, MagicCall> */
	private array $magicAccesses = [];

	/** @var array<string, ReflectionMethod|null> */
	private array $hookMethods = [];

	/**
	 * The nodes made for the driver's calls, kept for the trace: frames and memos know a call or a body by its identity.
	 *
	 * @var list<AstNode>
	 */
	private array $driven = [];

	private ?PathObserver $observer = null;

	private ?TraceRecorder $recorder = null;

	private ?HandlerArguments $handlerArguments = null;

	private ?Finality $finality = null;

	/** @var array<string, array{class-string<ClassHierarchyValueExtension>, string}> */
	private array $valueDependencies = [];

	/** @var array<string, array{list<array{ClassReflection, ReflectionMethod}>, bool}|null> */
	private array $implementations = [];

	/** @var array<string, true> */
	private array $joinedCalls = [];

	public function __construct(
		ReflectionProvider $reflectionProvider,
		MethodSummaries $summaries,
		CallResolver $calls,
		VendorBoundary $boundary,
		TraceHooks $hooks,
		ClassReflection $entryClass
	)
	{
		$this->reflectionProvider = $reflectionProvider;
		$this->catchResolver = new PhpstanCatchResolver($reflectionProvider);
		$this->summaries = $summaries;
		$this->calls = $calls;
		$this->boundary = $boundary;
		$this->hooks = $hooks;
		$this->domain = $hooks;
		$this->outcomes = $hooks instanceof ConditionOutcomes ? new AssumedOutcomes($hooks) : null;
		$this->positions = $hooks instanceof PositionEffects ? $hooks : null;
		$this->entryClass = $entryClass;
		$this->arguments = new ArgumentPassing($reflectionProvider);
	}

	public function observe(?PathObserver $observer): void
	{
		$this->observer = $observer;
	}

	/**
	 * @param TraceHooks|null $hooks hooks asked in place of the domain's, wrapping them (a recording of the domain's
	 *     trace); null asks the domain's again
	 */
	public function record(?TraceRecorder $recorder, ?TraceHooks $hooks = null): void
	{
		$this->recorder = $recorder;
		$this->hooks = $hooks ?? $this->domain;
	}

	public function handArguments(?HandlerArguments $arguments): void
	{
		$this->handlerArguments = $arguments;
	}

	/**
	 * In a closed project a call of an abstract method runs the implementation of each concrete class the class hierarchy
	 * knows, as that class; its answers become dependencies of the trace (getValueDependencies()).
	 */
	public function followImplementations(?Finality $finality): void
	{
		$this->finality = $finality;
	}

	/**
	 * The class hierarchy answers the trace rests on, for the dependent to record beside getReadFiles().
	 *
	 * @return list<array{class-string<ClassHierarchyValueExtension>, string}>
	 */
	public function getValueDependencies(): array
	{
		$dependencies = [];
		foreach ($this->valueDependencies as $dependency) {
			$dependencies[] = $dependency;
		}

		return $dependencies;
	}

	public function getEntryClass(): ClassReflection
	{
		return $this->entryClass;
	}

	/**
	 * How many paths entered a body, each call and each path counted: a measure of the trace's work that does not depend
	 * on the machine.
	 */
	public function getBodiesEntered(): int
	{
		return $this->bodiesEntered;
	}

	/**
	 * The bodies of the traced object entered so far, by declaring class and lower-cased method name.
	 *
	 * @return array<string, true>
	 */
	public function getEntered(): array
	{
		return $this->entered;
	}

	/**
	 * The bodies entered so far through a call of another body, by the same key.
	 *
	 * @return array<string, true>
	 */
	public function getCalled(): array
	{
		return $this->called;
	}

	/**
	 * @return list<string>
	 */
	public function getReadFiles(): array
	{
		$files = [];
		foreach ($this->readFiles as $file => $_) {
			$files[] = $file;
		}

		return $files;
	}

	public static function methodKey(string $declaringClass, string $methodName): string
	{
		return $declaringClass . '::' . strtolower($methodName);
	}

	public static function functionKey(string $functionName): string
	{
		return 'function ' . strtolower($functionName);
	}

	/**
	 * The class a function or a script's top level is composed for: one without members, so no call on $this,
	 * self, static or parent resolves.
	 */
	public static function freeClass(ReflectionProvider $reflectionProvider): ClassReflection
	{
		return $reflectionProvider->getClass(stdClass::class);
	}

	/**
	 * A first-party function entered from outside, without a call binding its parameters.
	 *
	 * @param list<PathState> $states
	 */
	public function invokeFunction(string $name, string $file, Function_ $node, array $states): Flow
	{
		$refusal = null;

		return $this->enterFunction($name, $file, $node, $states, null, null, $refusal) ?? Flow::of($states);
	}

	/**
	 * The top-level statements of a script, named by the label.
	 *
	 * @param list<PathState> $states
	 */
	public function invokeScript(Function_ $node, string $file, string $label, array $states): Flow
	{
		$free = self::freeClass($this->reflectionProvider);
		$key = $file . ':' . $node->name->toString();
		$this->readFiles[$file] = true;
		if ($this->summaries->of($node)->jumps()) {
			return Flow::of($states);
		}

		$frame = new Frame($free, $free, $node->name->toString(), $file, $key, $node, null, null, $label);
		$flow = $this->leaving($this->body($frame, $key, false, $states), $frame, null, null);

		return self::returning($flow, self::reasonFor($frame));
	}

	/**
	 * The method of that name the entry class resolves, entered as a call on $this would be.
	 *
	 * @param list<PathState> $states
	 */
	public function invokeNamed(string $methodName, array $states): Flow
	{
		$native = $this->entryClass->getNativeReflection();
		if (!$native->hasMethod($methodName)) {
			return Flow::of($states);
		}

		return $this->invoke($native->getMethod($methodName), $states);
	}

	/**
	 * A first-party method of the traced object run by the driver of the trace with arguments, each evaluated in the entry
	 * frame as what the parameter at its position holds; a method that is not first-party runs as invoke() runs it.
	 *
	 * @param list<Expr> $arguments
	 * @param list<PathState> $states
	 */
	public function invokeWith(ReflectionMethod $target, array $arguments, array $states): Flow
	{
		$file = $target->getFileName();
		if ($file === false || !$this->boundary->isFirstParty($file)) {
			return $this->invoke($target, $states);
		}

		$args = [];
		foreach ($arguments as $argument) {
			$args[] = new Arg($argument);
		}

		$caller = new Frame(
			$this->entryClass,
			$this->entryClass,
			'entry',
			'',
			'entry',
			$this->driven(new ClassMethod('entry')),
		);
		$call = $this->driven(new MethodCall(new Variable('this'), new Identifier($target->getName()), $args));
		$refusal = null;

		return $this->enter($target, $file, $states, $caller, $call, $this->entryClass, false, null, $refusal)
			?? $this->invoke($target, $states);
	}

	/**
	 * @template T of AstNode
	 * @param T $node
	 * @return T
	 */
	private function driven(AstNode $node): AstNode
	{
		$this->driven[] = $node;

		return $node;
	}

	/**
	 * A first-party method run by the driver of the trace with its parameters bound to objects, by position, as a
	 * closure's are (invokeClosure()).
	 *
	 * @param array<int, array<string, true>> $parameters
	 * @param list<PathState> $states
	 * @return Flow|null null where its body is not read
	 */
	public function invokeBound(ReflectionMethod $target, array $parameters, array $states): ?Flow
	{
		$file = $target->getFileName();
		if ($file === false || !$this->boundary->isFirstParty($file)) {
			return null;
		}

		$refusal = null;

		return $this->enter(
			$target,
			$file,
			$states,
			null,
			null,
			$this->entryClass,
			false,
			null,
			$refusal,
			$parameters,
		);
	}

	/**
	 * A method of the traced object run by the driver of the trace: entered when first-party, answered by a model, followed
	 * outside the first-party paths, and opaque - handed the traced object - when it cannot be read.
	 *
	 * @param list<PathState> $states
	 */
	public function invoke(ReflectionMethod $target, array $states): Flow
	{
		$file = $target->getFileName();
		$firstParty = $file !== false && $this->boundary->isFirstParty($file);
		if (!$firstParty) {
			$frame = new Frame(
				$this->entryClass,
				$this->entryClass,
				$target->getName(),
				'',
				'entry',
				$this->driven(new ClassMethod($target->getName())),
			);
			if ($this->hooks->models($target, $this->entryClass, $frame)) {
				return $this->runOn($target, $states);
			}
		}

		$refusal = null;
		$flow = $file === false || (!$firstParty && !$this->boundary->isReadable($file))
			? null
			: $this->enter($target, $file, $states, null, null, $this->entryClass, false, null, $refusal);
		if ($flow !== null) {
			return $flow;
		}

		$call = $this->driven(new MethodCall(new Variable('this'), new Identifier($target->getName())));
		$frame = new Frame(
			$this->entryClass,
			$this->entryClass,
			$target->getName(),
			$file === false ? '' : $file,
			'entry',
			$this->driven(new ClassMethod($target->getName())),
		);

		return $this->opaque(
			$call,
			$refusal ?? OpaqueCall::UNREADABLE,
			self::methodLabel($target),
			[$call->var],
			$frame,
			$states,
		);
	}

	/**
	 * A closure the driver runs itself, its parameters bound to objects by position.
	 *
	 * @param Closure|ArrowFunction $closure
	 * @param list<PathState> $states
	 * @param Frame|null $enclosing the frame the closure is written in, its captured variables read there; null for one
	 *     wired elsewhere, composed for the traced class
	 * @param array<int, array<string, true>> $parameters
	 */
	public function invokeClosure(
		$closure,
		ClassReflection $lexicalClass,
		string $file,
		array $states,
		?Frame $enclosing = null,
		array $parameters = []
	): Flow
	{
		$key = 'closure:' . spl_object_id($closure);
		if (in_array($key, $this->stack, true)) {
			return Flow::of($states);
		}

		$frame = new Frame(
			$enclosing === null ? $this->entryClass : $enclosing->getEntryClass(),
			$lexicalClass,
			'{closure}',
			$file,
			$key,
			$closure,
			null,
			null,
			null,
			$enclosing !== null && $enclosing->isForeign(),
			$enclosing,
		);
		$states = self::entered(
			$closure->params,
			$frame->activation(),
			$enclosing === null ? $states : $this->captured(
				$closure,
				ValueId::callable($enclosing->getFile(), $closure->getStartFilePos()),
				$frame,
				$enclosing,
				$states,
			),
		);
		foreach ($parameters as $position => $ids) {
			$param = $closure->params[$position] ?? null;
			if ($param === null || !$param->var instanceof Variable || !is_string($param->var->name)) {
				continue;
			}

			foreach ($states as $index => $state) {
				$states[$index] = $state->withLocal($frame->activation(), $param->var->name, $ids);
			}
		}

		if ($this->summaries->of($closure)->jumps()) {
			return Flow::of($this->unreadClosure($frame, $states));
		}

		$flow = $this->body($frame, $key, !$this->boundary->isFirstParty($frame->getStandingFile()), $states);
		if ($enclosing !== null) {
			$flow = self::capturedBack($closure, $frame, $enclosing, $flow);
		}

		return self::returning($this->leaving($flow, $frame, null, null), self::reasonFor($frame));
	}

	private static function methodLabel(ReflectionMethod $target): string
	{
		return $target->getDeclaringClass()->getName() . '::' . $target->getName() . '()';
	}

	/**
	 * @param list<Node> $program
	 * @param list<PathState> $states
	 */
	public function program(array $program, Frame $frame, array $states): Flow
	{
		$reason = self::reasonFor($frame);
		$out = new Flow();
		$entered = $states !== [];
		$throwing = $this->open > 0;
		$recorded = false;
		foreach ($program as $index => $node) {
			if ($states === []) {
				if ($entered) {
					$out = $this->unreachableTail(array_slice($program, $index), $frame, $out);
				}

				break;
			}

			if ($node instanceof Leaf) {
				$mayThrow = $throwing && $node->mayThrow();
				$next = [];
				$stmt = $node->getStmt();
				$created = $node->getCreated();
				$access = $this->scopeAccess[spl_object_id($stmt)] ??= ScopeAccess::of($stmt);
				$terminable = $this->domain instanceof TerminatingOperations && !$node->isSplit()
					? $this->terminable[spl_object_id($stmt)] ??= self::terminable($stmt)
					: [];
				foreach ($states as $state) {
					$thrown = $terminable !== [] ? $this->thrownAt($terminable, $frame, $state) : null;
					if ($thrown !== null) {
						foreach ($thrown as $class) {
							$out->add(
								Flow::THROW,
								$state->withVar(self::THROWN, ThrownClass::of($class)->key()),
								$reason,
							);
						}

						continue;
					}

					if ($mayThrow && !$recorded) {
						self::throwingAt($out, [$state], $reason);
					}

					if ($created !== []) {
						$state = $this->created($created, $frame, $state, true);
					}

					if ($access !== 0) {
						$state = $this->exposedScope($stmt, $access, $frame, $state);
					}

					if ($this->observer !== null) {
						$this->observer->reached($stmt, $frame, $state);
					}

					$assigned = Values::assigned(
						$node,
						$frame,
						$this->positions !== null && $node->isSplit()
							? $this->positions->splitLeaf($node, $frame, $state)
							: $this->hooks->leaf($stmt, $frame, $state),
						$this->hooks,
						$this->reflectionProvider,
					);
					foreach ($this->storedCallables($stmt, $node, $frame, [$assigned]) as $ran) {
						$next[] = $ran;
					}
				}

				$states = $next;
				if ($mayThrow) {
					self::throwingAt($out, $states, $reason);
				}

				$recorded = $mayThrow;
				$asserted = $this->outcomes !== null ? $node->getAsserted() : null;
				if ($asserted !== null) {
					$states = $this->entering($asserted, true, $frame, $states);
					$recorded = false;
				}

				continue;
			}

			if ($node instanceof Operation || $node instanceof Assignment) {
				$mayThrow = $throwing && $node->mayThrow();
				if ($mayThrow && !$recorded) {
					self::throwingAt($out, $states, $reason);
				}

				$states = $node instanceof Operation
					? $this->operation($node, $frame, $states, $out, $reason)
					: $this->assignment($node, $frame, $this->createdBefore($program, $index, $node, $frame, $states));
				if ($mayThrow) {
					self::throwingAt($out, $states, $reason);
				}

				$recorded = $mayThrow;

				continue;
			}

			if ($node instanceof Jump) {
				if ($node->getKind() === Jump::THROW) {
					$thrown = [];
					foreach ($states as $state) {
						$thrown[] = $node->getThrown() === null
							? $state->withoutVar(self::THROWN)
							: $state->withVar(self::THROWN, $node->getThrown());
					}

					$states = $thrown;
				}

				$out->addAll(self::jumpBucket($node), $states, $reason);
				$states = [];

				continue;
			}

			$mayThrow = $throwing
				&& ($node instanceof CallSite || $node instanceof PropertyAccess || $node instanceof MagicCall);
			if ($mayThrow && !$recorded) {
				self::throwingAt($out, $states, $reason);
			}

			if ($node instanceof CallSite) {
				$flow = $this->callSite($node, $frame, $states);
			} elseif ($node instanceof Branch) {
				$flow = $this->branch($node, $frame, $states);
			} elseif ($node instanceof Loop) {
				$flow = $this->loop($node, $frame, $states);
			} elseif ($node instanceof TryNode) {
				$flow = $this->tryNode($node, $frame, $states);
			} elseif ($node instanceof PropertyAccess) {
				$flow = $this->propertyAccess($node, $frame, $states);
			} else {
				assert($node instanceof MagicCall);
				$flow = $this->magicCall($node, $frame, $states);
			}

			$out->absorbExits($flow, $reason);
			$states = $flow->states(Flow::NEXT);
			if ($mayThrow) {
				self::throwingAt($out, $states, $reason);
			}

			$recorded = $mayThrow;
		}

		$out->addAll(Flow::NEXT, $states, $reason);

		return $out;
	}

	/**
	 * A clone or include of a split statement where it runs: a path the hooks say it always throws on leaves by the
	 * throw, a catch of the class continuing.
	 *
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private function operation(Operation $node, Frame $frame, array $states, Flow $out, string $reason): array
	{
		if (!$this->domain instanceof TerminatingOperations) {
			return $states;
		}

		$running = [];
		foreach ($states as $state) {
			$thrown = $this->thrownAt([$node->getOperation()], $frame, $state);
			if ($thrown === null) {
				$running[] = $state;

				continue;
			}

			foreach ($thrown as $class) {
				$out->add(Flow::THROW, $state->withVar(self::THROWN, ThrownClass::of($class)->key()), $reason);
			}
		}

		return $running;
	}

	/**
	 * An assignment nested in a split statement where it completes, told to the hooks (PositionEffects): the operands
	 * after it read what it wrote.
	 *
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private function assignment(Assignment $node, Frame $frame, array $states): array
	{
		$assignment = $node->getAssignment();
		$assigned = [];
		foreach ($states as $state) {
			if ($this->positions !== null) {
				$state = $this->positions->assigned($assignment, $frame, $state);
			}

			$assigned[] = Values::assignment($assignment, $frame, $state, $this->hooks, $this->reflectionProvider);
		}

		return $assigned;
	}

	/**
	 * Paths of any way out of a body that may not run, running on: none carries a class thrown any more.
	 *
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private static function runningOn(array $states): array
	{
		$running = [];
		foreach ($states as $state) {
			$running[] = $state->withoutVar(self::THROWN);
		}

		return $running;
	}

	/**
	 * The paths at a position of a try that may throw, before and after it: each may leave by a throw of an unknown
	 * class, marked as one the code does not throw itself (IMPLICIT).
	 *
	 * @param list<PathState> $states
	 */
	private static function throwingAt(Flow $out, array $states, string $reason): void
	{
		foreach ($states as $state) {
			$out->add(Flow::THROW, $state->withoutVar(self::THROWN)->withVar(self::IMPLICIT, null), $reason);
		}
	}

	/**
	 * The paths entering code on an outcome of the condition, as the hooks refine them (ConditionOutcomes).
	 *
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private function entering(Expr $condition, bool $outcome, Frame $frame, array $states): array
	{
		return $this->outcomes === null || $states === []
			? $states
			: $this->outcomes->of($condition, $outcome, $frame, $states);
	}

	/**
	 * @param list<Node> $tail
	 */
	private function unreachableTail(array $tail, Frame $frame, Flow $out): Flow
	{
		$stmts = [];
		foreach (MethodSummary::leavesOf($tail) as [$stmt]) {
			$stmts[] = $stmt;
		}

		if ($stmts === []) {
			return $out;
		}

		return $out->mapped(fn (PathState $state): PathState => $this->hooks->unreachable($stmts, $frame, $state));
	}

	/**
	 * @param list<PathState> $states
	 */
	private function callSite(CallSite $node, Frame $frame, array $states): Flow
	{
		$call = $node->getCall();
		if ($node->isIterated()) {
			$this->iterated[spl_object_id($call)] = true;
		}

		$states = $this->callableArms($call, $frame, $this->closureArms(
			$call,
			$frame,
			$this->createdInArguments($call, $frame, $states),
		));
		if ($states === []) {
			return new Flow();
		}

		$reached = [];
		foreach ($states as $state) {
			$state = $this->hooks->beforeCall($call, $frame, $state);
			if ($this->positions !== null && $node->inSplitLeaf()) {
				$state = $this->positions->called($call, $frame, $state);
			}

			$reached[] = $state;
			if ($this->observer !== null) {
				$this->observer->reached($call, $frame, $state);
			}
		}

		$states = $reached;

		if ($call instanceof FuncCall) {
			return $this->functionCall($call, $frame, $states);
		}

		if ($call instanceof New_) {
			return $this->construction($call, $frame, $states);
		}

		$parentHook = $call instanceof StaticCall ? $this->parentHook($call, $frame) : null;
		if ($parentHook !== null) {
			return $this->dispatch(
				$parentHook,
				$call,
				$frame,
				$states,
				$frame->getEntryClass(),
				$frame->isForeign(),
				new Variable('this'),
			);
		}

		$own = $this->calls->resolve($call, $frame->getEntryClass(), $frame->getLexicalClass());
		if ($own !== null) {
			$flow = $this->dispatch(
				$own,
				$call,
				$frame,
				$states,
				$frame->getEntryClass(),
				$frame->isForeign(),
				$call instanceof StaticCall ? new Variable('this') : $call->var,
			);

			return self::isLateBound($call, $frame) && !$this->joinedAll($call, $frame->getEntryClass())
				? $this->overridden($own, $frame->getEntryClass(), $call, $frame, $states, $flow)
				: $flow;
		}

		$onThis = !$call instanceof StaticCall
			&& $call->var instanceof Variable
			&& $call->var->name === 'this'
			&& !$frame->isFree();
		if ($onThis) {
			$event = $this->event($call, $frame->getEntryClass(), $frame, $states);
			if ($event !== null) {
				return $event;
			}
		}

		[$handing, $passing] = $this->handing($call, $frame, $states);
		$out = Flow::of($passing);
		if ($passing !== [] && $this->neverReturns($call, $frame)) {
			$out = self::ended($out);
		}

		$groups = [];
		foreach ($handing as $state) {
			$receiver = $this->foreignReceiver($call, $frame, $state);
			$group = $receiver === null ? '' : $receiver->getName();
			$groups[$group][0] = $receiver;
			$groups[$group][1][] = $state;
		}

		foreach ($groups as [$receiver, $group]) {
			$out->absorb($this->foreignCall($call, $frame, $group, $receiver), self::reasonFor($frame));
		}

		return $out;
	}

	/**
	 * Whether the call is on the traced object of its own class (`$this->`, `static::`), whose runtime class may be a
	 * subclass.
	 *
	 * @param MethodCall|NullsafeMethodCall|StaticCall $call
	 */
	private static function isLateBound($call, Frame $frame): bool
	{
		if ($frame->isForeign() || $frame->isFree()) {
			return false;
		}

		if ($call instanceof StaticCall) {
			return $call->class instanceof Name && strtolower($call->class->toString()) === 'static';
		}

		return $call->var instanceof Variable && $call->var->name === 'this';
	}

	/**
	 * The paths of a call that may run an override the trace does not read: those running the body it read, and those
	 * handing what the call is handed to the override.
	 *
	 * @param MethodCall|NullsafeMethodCall|StaticCall $call
	 * @param list<PathState> $states
	 */
	private function overridden(
		ReflectionMethod $target,
		ClassReflection $receiver,
		$call,
		Frame $frame,
		array $states,
		Flow $flow
	): Flow
	{
		if (!$this->hooks->mayOverride($target, $receiver, $frame)) {
			return $flow;
		}

		$flow->absorb(
			$this->opaque(
				$call,
				OpaqueCall::OVERRIDABLE,
				self::methodLabel($target),
				self::handedBy($call, $frame),
				$frame,
				$states,
			),
			self::reasonFor($frame),
		);

		return $flow;
	}

	/**
	 * @param MethodCall|NullsafeMethodCall|StaticCall $call
	 * @param list<PathState> $states
	 */
	private function foreignCall($call, Frame $frame, array $states, ?ClassReflection $receiver): Flow
	{
		$target = $receiver === null || !$call->name instanceof Identifier
			? null
			: $this->calls->nativeMethodOn($receiver, $call->name->toString());
		if ($receiver !== null && $target === null && !$call instanceof StaticCall) {
			$event = $this->event($call, $receiver, $frame, $states);
			if ($event !== null) {
				return $event;
			}

			[$modelled, $unmodelled] = $this->undeclared($call, $receiver, $frame, $states);
			if ($unmodelled === []) {
				return $modelled;
			}

			if (count($unmodelled) !== count($states)) {
				$modelled->absorb(
					$this->opaque(
						$call,
						OpaqueCall::UNRESOLVED,
						null,
						self::handedBy($call, $frame),
						$frame,
						$unmodelled,
					),
					'',
				);

				return $modelled;
			}
		}

		if ($receiver === null || $target === null) {
			return $this->opaque($call, OpaqueCall::UNRESOLVED, null, self::handedBy($call, $frame), $frame, $states);
		}

		$flow = $this->dispatch(
			$target,
			$call,
			$frame,
			$states,
			$receiver,
			true,
			$call instanceof StaticCall ? null : $call->var,
		);

		return !$call instanceof StaticCall
			&& !$this->joinedAll($call, $receiver)
			&& $this->typedByHooks($call->var, $frame, $states[0])
			? $this->overridden($target, $receiver, $call, $frame, $states, $flow)
			: $flow;
	}

	/**
	 * A call of a method the receiver's class does not declare (a magic or an extension method) the hooks model on some
	 * paths, and the paths they do not.
	 *
	 * @param MethodCall|NullsafeMethodCall $call
	 * @param list<PathState> $states
	 * @return array{Flow, list<PathState>}
	 */
	private function undeclared($call, ClassReflection $receiver, Frame $frame, array $states): array
	{
		$flow = new Flow();
		$unmodelled = [];
		foreach ($states as $state) {
			$effect = $this->hooks->undeclaredCall($receiver, $call, $frame, $state);
			if ($effect === null) {
				$unmodelled[] = $state;

				continue;
			}

			$flow->add($effect[0], $effect[1], '');
			if (isset($effect[2])) {
				$flow->add(Flow::NEXT, $effect[2], '');
			}
		}

		return [$flow, $unmodelled];
	}

	/** Whether the domain typed the receiver, rather than it being the traced object or an allocation of a known class. */
	private function typedByHooks(Expr $receiver, Frame $frame, PathState $state): bool
	{
		$ids = Values::of($receiver, $frame, $state, $this->hooks);
		if ($ids === []) {
			return true;
		}

		foreach ($ids as $id => $_) {
			if ($id !== ValueId::ENTRY && !ValueId::isAllocation($id)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a call on another object that hands nothing traced never returns: a static call on a named class, or a
	 * call of a name the hooks may take as terminating, is resolved to tell.
	 *
	 * @param MethodCall|NullsafeMethodCall|StaticCall $call
	 */
	private function neverReturns($call, Frame $frame): bool
	{
		$key = spl_object_id($call) . "\0" . $frame->getKey();
		if (isset($this->neverReturning[$key])) {
			return $this->neverReturning[$key];
		}

		if (
			!$call->name instanceof Identifier
			|| (!$call instanceof StaticCall && !$this->hooks->mayTerminate($call->name->toString()))
			|| ($call instanceof StaticCall && !$call->class instanceof Name)
		) {
			return $this->neverReturning[$key] = false;
		}

		$name = $call->name->toString();
		if ($call instanceof StaticCall) {
			$class = $call->class->toString();
			$receiver = $this->reflectionProvider->hasClass($class)
				&& !in_array(strtolower($class), ['self', 'static', 'parent'], true)
				? $this->reflectionProvider->getClass($class)
				: null;
		} else {
			$receiver = $this->hooks->receiverClass($call->var, $frame);
		}

		$target = $receiver === null ? null : $this->calls->nativeMethodOn($receiver, $name);

		return $this->neverReturning[$key] = $receiver !== null
			&& $target !== null
			&& ($this->declaresNever($target) || $this->hooks->terminates($target, $receiver, $frame));
	}

	/**
	 * The paths on which the call hands over a traced value, or calls an object holding a handler whose body the trace
	 * reads (an event it fires runs the handler), and those on which it does not, which the trace does not enter.
	 *
	 * @param list<PathState> $states
	 * @return array{list<PathState>, list<PathState>}
	 */
	private function handing(CallLike $call, Frame $frame, array $states): array
	{
		$handing = [];
		$passing = [];
		foreach ($states as $state) {
			if ($this->hooks->handsOver($call, $frame, $state) || $this->holdsReadHandler($call, $frame, $state)) {
				$handing[] = $state;
			} else {
				$passing[] = $state;
			}
		}

		return [$handing, $this->passedByReference($call, $frame, $passing)];
	}

	private function holdsReadHandler(CallLike $call, Frame $frame, PathState $state): bool
	{
		if (!$call instanceof MethodCall && !$call instanceof NullsafeMethodCall) {
			return false;
		}

		foreach (Values::of($call->var, $frame, $state, $this->hooks) as $object => $_) {
			if (!Values::holdsFields($object, $this->hooks)) {
				continue;
			}

			foreach ($state->fields($object) as $held) {
				foreach ($held as $id => $__) {
					if (ValueId::isCallable($id) && $state->field($id, Values::READABLE) !== []) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * An event of the receiver: each handler known runs as an arm the path may skip, the handlers appended by code the
	 * trace does not read are handed the arguments.
	 *
	 * @param MethodCall|NullsafeMethodCall $call
	 * @param list<PathState> $states
	 */
	private function event($call, ClassReflection $receiver, Frame $frame, array $states): ?Flow
	{
		$handlers = $this->hooks->eventHandlers($call, $receiver, $frame);
		if ($handlers === null) {
			return null;
		}

		$states = $this->appendedHandlers($handlers, $call, $frame, $this->handlers($handlers, $call, $frame, $states));

		$arguments = [];
		foreach ($call->getArgs() as $arg) {
			$arguments[] = $arg->value;
		}

		return $this->opaque($call, OpaqueCall::UNRESOLVED, null, $arguments, $frame, $states);
	}

	/**
	 * @param list<array{0: Expr, 1: Frame, 2?: array<string, array<string, true>>}> $own
	 * @param MethodCall|NullsafeMethodCall $call
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private function appendedHandlers(array $own, $call, Frame $frame, array $states): array
	{
		if (!$call->name instanceof Identifier) {
			return $states;
		}

		$event = $call->name->toString();
		$ownNodes = [];
		foreach ($own as $entry) {
			// A handler written in a frame the trace is not running knows less of its captures than the same callable
			// held where the trace followed its creation.
			if (!isset($entry[2])) {
				$ownNodes[spl_object_id($entry[0])] = true;
			}
		}

		$reason = sprintf('in a handler of %s, which the event may not run', $frame->label());
		$hidden = "\0handlers:" . spl_object_id($call);
		$out = [];
		foreach ($states as $state) {
			$ids = [];
			foreach (Values::of($call->var, $frame, $state, $this->hooks) as $object => $_) {
				if (!Values::holdsFields($object, $this->hooks)) {
					continue;
				}

				foreach ($state->field($object, $event) as $id => $__) {
					if (
						ValueId::isCallable($id)
						&& isset($this->callables[$id])
						&& !isset($ownNodes[spl_object_id($this->callables[$id][0])])
					) {
						$ids[$id] = true;
					}
				}
			}

			if ($ids === []) {
				$out[] = $state;

				continue;
			}

			$flow = $this->runCallableValue(
				new Variable($hidden),
				$call,
				$call->getArgs(),
				false,
				$reason,
				$frame,
				[$state->withLocal($frame->activation(), $hidden, $ids)],
				$this->handlerArguments,
			);
			foreach ($flow->states(Flow::NEXT) as $ran) {
				$out[] = $ran->withLocal($frame->activation(), $hidden, []);
			}
		}

		return $out;
	}

	/**
	 * @param list<array{0: Expr, 1: Frame, 2?: array<string, array<string, true>>}> $handlers
	 * @param MethodCall|NullsafeMethodCall $call
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private function handlers(array $handlers, $call, Frame $frame, array $states): array
	{
		$reason = sprintf('in a handler of %s, which the event may not run', $frame->label());
		foreach ($handlers as $entry) {
			[$handler, $written] = $entry;
			$held = $entry[2] ?? [];
			$joined = Flow::of($states);
			if ($handler instanceof Closure || $handler instanceof ArrowFunction) {
				$flow = $this->runClosure($handler, $written, null, $call, $frame, $states, $held);
				foreach ($flow->buckets() as $bucket) {
					$joined->addAll(Flow::NEXT, self::runningOn($flow->states($bucket)), $reason);
				}
			} else {
				foreach ($states as $state) {
					$target = $this->creationTarget($handler, $written, self::holding($state, $written, $held), null);
					$flow = $target === null ? new Flow() : $this->runTarget(
						$target,
						$call,
						$call->getArgs(),
						$frame,
						[$state],
					);
					foreach ($flow->buckets() as $bucket) {
						$joined->addAll(Flow::NEXT, self::runningOn($flow->states($bucket)), $reason);
					}
				}
			}

			$states = $joined->states(Flow::NEXT);
		}

		return $states;
	}

	/**
	 * @param array<string, array<string, true>> $held
	 */
	private static function holding(PathState $state, Frame $frame, array $held): PathState
	{
		foreach ($held as $name => $ids) {
			$state = $state->withLocal($frame->activation(), $name, $ids);
		}

		return $state;
	}

	/**
	 * An event of the traced object a framework fires where the trace does not read it: the handlers its first-party
	 * bodies append run as arms the path may skip, with the arguments evaluated in the entry frame.
	 *
	 * @param list<Expr> $arguments
	 * @param list<PathState> $states
	 */
	public function fireEvent(string $event, array $arguments, array $states): Flow
	{
		$args = [];
		foreach ($arguments as $argument) {
			$args[] = new Arg($argument);
		}

		$frame = new Frame(
			$this->entryClass,
			$this->entryClass,
			$event,
			'',
			'entry',
			$this->driven(new ClassMethod($event)),
		);
		$call = $this->driven(new MethodCall(new Variable('this'), new Identifier($event), $args));
		$handlers = $this->hooks->eventHandlers($call, $this->entryClass, $frame);

		return Flow::of(
			$handlers === null || $states === [] ? $states : $this->handlers($handlers, $call, $frame, $states),
		);
	}

	/**
	 * The class a call on another object than $this names: an explicit class of a static call, or the receiver's
	 * class as the domain types it.
	 *
	 * @param MethodCall|NullsafeMethodCall|StaticCall $call
	 */
	private function foreignReceiver($call, Frame $frame, PathState $state): ?ClassReflection
	{
		if ($call instanceof StaticCall) {
			if (!$call->class instanceof Name) {
				return $this->receiverClass($call->class, $frame, $state);
			}

			$name = $call->class->toString();
			if (in_array(strtolower($name), ['self', 'static', 'parent'], true)) {
				return null;
			}

			return $this->reflectionProvider->hasClass($name) ? $this->reflectionProvider->getClass($name) : null;
		}

		return $this->receiverClass($call->var, $frame, $state);
	}

	/**
	 * A value that is the traced object dispatches on the traced class, one created with a traced value on the class
	 * it was created of.
	 */
	private function receiverClass(Expr $receiver, Frame $frame, PathState $state): ?ClassReflection
	{
		$ids = Values::of($receiver, $frame, $state, $this->hooks);
		if (isset($ids[ValueId::ENTRY])) {
			return $this->entryClass;
		}

		$allocated = null;
		foreach ($ids as $id => $_) {
			$class = ValueId::isAllocation($id) ? ValueId::allocatedClass($id) : null;
			if ($class === null || ($allocated !== null && $allocated !== $class)) {
				$allocated = null;

				break;
			}

			$allocated = $class;
		}

		return $allocated !== null && $this->reflectionProvider->hasClass($allocated)
			? $this->reflectionProvider->getClass($allocated)
			: $this->hooks->receiverClass($receiver, $frame);
	}

	/**
	 * @param MethodCall|NullsafeMethodCall|StaticCall|New_ $call
	 * @param list<PathState> $states
	 */
	private function dispatch(
		ReflectionMethod $target,
		CallLike $call,
		Frame $frame,
		array $states,
		ClassReflection $entryClass,
		bool $foreign,
		?Expr $receiver
	): Flow
	{
		if ($this->hooks->skipsCall($target, $frame)) {
			return Flow::of($states);
		}

		if ($target->isAbstract() && !$foreign && $entryClass->isAbstract()) {
			return ($call instanceof New_
				? null
				: $this->implemented($target, $call, $frame, $states, $entryClass, $foreign, $receiver))
				?? $this->unimplemented($target, $frame, $states);
		}

		$file = $target->getFileName();
		$modelled = null;
		if ($target->isAbstract() && !$call instanceof New_) {
			$modelled = $this->hooks->models($target, $entryClass, $frame);
			if ($modelled) {
				return $this->modelled($target, $call, $frame, $states);
			}

			$joined = $this->implemented($target, $call, $frame, $states, $entryClass, $foreign, $receiver);
			if ($joined !== null) {
				return $joined;
			}
		}

		if ($file !== false && $this->boundary->isFirstParty($file)) {
			if (!$call instanceof New_ && $this->hooks->replaces($target, $entryClass, $frame)) {
				return $this->modelled($target, $call, $frame, $states);
			}

			$refusal = null;
			$flow = $this->enter($target, $file, $states, $frame, $call, $entryClass, $foreign, $receiver, $refusal);
			if ($flow === null) {
				return $this->opaque(
					$call,
					$refusal ?? OpaqueCall::UNREADABLE,
					self::methodLabel($target),
					self::handedBy($call, $frame),
					$frame,
					$states,
				);
			}

			return $this->hooks->terminates($target, $entryClass, $frame) ? self::ended($flow) : $flow;
		}

		if ($modelled ?? $this->hooks->models($target, $entryClass, $frame)) {
			return $call instanceof New_
				? $this->runOn($target, $states)
				: $this->modelled($target, $call, $frame, $states);
		}

		if ($target->isInternal()) {
			$declaring = $target->getDeclaringClass()->getName();
			if (
				!$call->isPartialFunctionApplication()
				&& $this->reflectionProvider->hasClass($declaring)
				&& $this->reflectionProvider->getClass($declaring)->hasNativeMethod($target->getName())
			) {
				$states = $this->keptCallables(
					$this->reflectionProvider->getClass($declaring)->getNativeMethod($target->getName())
						->getVariants()[0]->getParameters(),
					true,
					$call,
					$frame,
					$states,
				);
			}

			return $this->opaque(
				$call,
				OpaqueCall::UNREADABLE,
				self::methodLabel($target),
				self::internalHanded($target, $call, $frame),
				$frame,
				$states,
			);
		}

		$refusal = null;
		$flow = $file === false || !$this->boundary->isReadable($file)
			? null
			: $this->enter($target, $file, $states, $frame, $call, $entryClass, $foreign, $receiver, $refusal);
		$flow ??= $this->opaque(
			$call,
			$refusal ?? OpaqueCall::UNREADABLE,
			self::methodLabel($target),
			self::handedBy($call, $frame),
			$frame,
			$states,
		);

		return $this->declaresNever($target) || $this->hooks->terminates($target, $entryClass, $frame)
			? self::ended($flow)
			: $flow;
	}

	/**
	 * An abstract method on a receiver of a class whose concrete subclasses a closed project's class hierarchy lists: the
	 * join of each one's implementation, entered as a call on an object of that class.
	 *
	 * @param MethodCall|NullsafeMethodCall|StaticCall $call
	 * @param list<PathState> $states
	 * @return Flow|null null where the hierarchy does not answer: the call is then not joined
	 */
	private function implemented(
		ReflectionMethod $target,
		CallLike $call,
		Frame $frame,
		array $states,
		ClassReflection $receiver,
		bool $foreign,
		?Expr $receiverExpr
	): ?Flow
	{
		$implementations = $this->implementations($target, $receiver);
		if ($implementations === null) {
			return null;
		}

		[$known, $opaque] = $implementations;
		$out = new Flow();
		$reason = self::reasonFor($frame);
		foreach ($known as [$class, $method]) {
			$out->absorb($this->dispatch($method, $call, $frame, $states, $class, $foreign, $receiverExpr), $reason);
		}

		if (!$opaque) {
			$this->joinedCalls[spl_object_id($call) . "\0" . $receiver->getName()] = true;

			return $out;
		}

		if (!$foreign && $receiver->isAbstract()) {
			$out->absorb($this->unimplemented($target, $frame, $states), $reason);

			return $out;
		}

		$out->absorb(
			$this->opaque(
				$call,
				OpaqueCall::UNREADABLE,
				self::methodLabel($target),
				self::handedBy($call, $frame),
				$frame,
				$states,
			),
			$reason,
		);

		return $this->declaresNever($target) || $this->hooks->terminates($target, $receiver, $frame)
			? self::ended($out)
			: $out;
	}

	/** Whether the call ran every implementation an object of the receiver's class can have, so no override is left out. */
	private function joinedAll(CallLike $call, ClassReflection $receiver): bool
	{
		return isset($this->joinedCalls[spl_object_id($call) . "\0" . $receiver->getName()]);
	}

	/**
	 * @return array{list<array{ClassReflection, ReflectionMethod}>, bool}|null
	 */
	private function implementations(ReflectionMethod $target, ClassReflection $receiver): ?array
	{
		$finality = $this->finality;
		if ($finality === null || !$finality->isClosedProject()) {
			return null;
		}

		$name = $target->getName();
		$key = $receiver->getName() . '::' . strtolower($name);
		if (array_key_exists($key, $this->implementations)) {
			return $this->implementations[$key];
		}

		$consumer = $this->entryClass->getFileName() ?? $receiver->getFileName();
		$dependency = $finality->dependency($receiver, $consumer);
		if ($dependency !== null) {
			$this->valueDependencies[$dependency[0] . "\0" . $dependency[1]] = $dependency;
		}

		$answer = $finality->hierarchyOf($receiver, $consumer);
		$concrete = $answer === null ? [] : $answer->getConcreteSubclasses();
		if ($answer === null || $concrete === [] || count($concrete) > self::MAX_IMPLEMENTATIONS) {
			return $this->implementations[$key] = null;
		}

		$opaque = $answer->countsTests() && ($answer->getDoubles() !== [] || $answer->getUnknownDoubles() !== []);
		$known = [];
		foreach ($concrete as $subclass) {
			$class = $this->reflectionProvider->hasClass($subclass['name'])
				? $this->reflectionProvider->getClass($subclass['name'])
				: null;
			$native = $class === null ? null : $class->getNativeReflection();
			$method = $native !== null && $native->hasMethod($name) ? $native->getMethod($name) : null;
			if ($class === null || $method === null || $method->isAbstract()) {
				$opaque = true;

				continue;
			}

			$known[] = [$class, $method];
		}

		return $this->implementations[$key] = [$known, $opaque];
	}

	/**
	 * @param MethodCall|NullsafeMethodCall|StaticCall $call
	 * @param list<PathState> $states
	 */
	private function modelled(ReflectionMethod $target, CallLike $call, Frame $frame, array $states): Flow
	{
		$flow = new Flow();
		$never = $this->declaresNever($target);
		foreach ($this->handedToModel($target, $call, $frame, $states) as $state) {
			$effect = $this->hooks->boundaryCall($target, $call, $frame, $state);
			if ($effect === null) {
				$flow->add($never ? Flow::THROW : Flow::NEXT, $state, '');
				if ($never) {
					$flow->add(Flow::EXIT, $state, '');
				}

				continue;
			}

			$flow->add($effect[0], $effect[1], '');
			if (isset($effect[2])) {
				$flow->add(Flow::NEXT, $effect[2], '');
			}
		}

		return $flow;
	}

	/**
	 * A hooked property read or written runs its hook as a call on the object would, a write with the value assigned
	 * bound to the hook's parameter; what a `get` hook returns is the value of the read.
	 *
	 * @param list<PathState> $states
	 */
	private function propertyAccess(PropertyAccess $node, Frame $frame, array $states): Flow
	{
		$fetch = $node->getFetch();
		assert($fetch->name instanceof Identifier);
		$kind = $node->isWrite() ? 'set' : 'get';
		// a hook ran at the isset test before the read of a set property, and unsetting a hooked property fails
		$hooked = $node->getKind() !== PropertyAccess::READ_SET && $node->getKind() !== PropertyAccess::UNSET;
		$name = $fetch->name->toString();
		$onThis = $fetch->var instanceof Variable && $fetch->var->name === 'this' && !$frame->isFree();
		$key = spl_object_id($fetch) . "\0" . $kind;
		$value = $node->getValue();
		$call = $this->hookCalls[$key] ??= new MethodCall(
			$fetch->var,
			new Identifier('$' . $name . '::' . $kind),
			$value === null ? [] : [new Arg($value)],
			$fetch->getAttributes(),
		);

		$out = new Flow();
		foreach ($states as $state) {
			$class = $onThis ? $frame->getEntryClass() : $this->receiverClass($fetch->var, $frame, $state);
			$hook = $class === null || !$hooked ? null : $this->hook($class, $name, $kind);
			if ($hook === null) {
				$magic = $class === null ? null : $this->magicAccess($class, $node, $name, $frame);
				if ($magic !== null) {
					$out->absorb($this->magicCall($magic, $frame, [$state]), self::reasonFor($frame));

					continue;
				}

				$out->add(Flow::NEXT, $state, '');

				continue;
			}

			if ($onThis) {
				$flow = $this->dispatch($hook, $call, $frame, [$state], $class, $frame->isForeign(), $fetch->var);
			} elseif ($this->hooks->handsOver($call, $frame, $state)) {
				$flow = $this->dispatch($hook, $call, $frame, [$state], $class, true, $fetch->var);
			} else {
				$out->add(Flow::NEXT, $state, '');

				continue;
			}

			$out->absorb($this->resultOf($flow, $call, $fetch, $frame), self::reasonFor($frame));
		}

		return $out;
	}

	/**
	 * A method PHP calls by itself runs on the objects of the trace whose class declares it (the traced object, an
	 * allocation): a call on any other object runs nothing the trace follows, yet a receiver holding one is reached.
	 *
	 * @param list<PathState> $states
	 */
	private function magicCall(MagicCall $node, Frame $frame, array $states): Flow
	{
		$call = $node->getCall();
		$method = $call->name instanceof Identifier ? $call->name->toString() : '';
		$out = new Flow();
		foreach ($states as $state) {
			$ids = Values::of($call->var, $frame, $state, $this->hooks);
			$class = null;
			foreach ($ids as $id => $_) {
				if ($id === ValueId::ENTRY || Values::holdsFields($id, $this->hooks)) {
					$class = $this->receiverClass($call->var, $frame, $state);

					break;
				}
			}

			if ($class === null || !$class->getNativeReflection()->hasMethod($method)) {
				if ($this->observer !== null && $ids !== []) {
					$this->observer->reached($call, $frame, $state);
				}

				$out->add(Flow::NEXT, $state, '');

				continue;
			}

			$out->absorb($this->callSite(new CallSite($call), $frame, [$state]), self::reasonFor($frame));
		}

		return $out;
	}

	/**
	 * A property the class does not declare, accessed on an object of a class declaring the magic method of the access,
	 * runs it; one the domain names the getter or setter of (`TraceHooks::magicAccessor()`) runs that method.
	 */
	private function magicAccess(ClassReflection $class, PropertyAccess $node, string $name, Frame $frame): ?MagicCall
	{
		$method = self::MAGIC_ACCESSES[$node->getKind()];
		if (!$class->getNativeReflection()->hasMethod($method)) {
			return null;
		}

		// a declared property is read directly, unless it is a private one of another class than the one reading it
		for ($declaring = $class; $declaring !== null; $declaring = $declaring->getParentClass()) {
			$native = $declaring->getNativeReflection();
			if (!$native->hasProperty($name)) {
				continue;
			}

			$property = $native->getProperty($name);
			if (
				!$property->isPrivate()
				|| $property->getDeclaringClass()->getName() === $frame->getLexicalClass()->getName()
			) {
				return null;
			}
		}

		$fetch = $node->getFetch();
		$accessor = $method === '__get' || $method === '__set'
			? $this->hooks->magicAccessor($class, $name, $node->isWrite())
			: null;
		if ($accessor !== null && $class->getNativeReflection()->hasMethod($accessor)) {
			$value = $node->getValue();

			return $this->magicAccesses[spl_object_id($fetch) . "\0" . $accessor] ??= new MagicCall(
				new MethodCall(
					$fetch->var,
					new Identifier($accessor),
					$node->isWrite() && $value !== null ? [new Arg($value, false, false, $fetch->getAttributes())] : [],
					$fetch->getAttributes(),
				),
			);
		}

		$key = spl_object_id($fetch) . "\0" . $method;
		$args = [new Arg(new String_($name), false, false, $fetch->getAttributes())];
		if ($node->isWrite()) {
			$args[] = new Arg(
				$node->getValue() ?? new ConstFetch(new Name('null')),
				false,
				false,
				$fetch->getAttributes(),
			);
		}

		return $this->magicAccesses[$key] ??= new MagicCall(
			new MethodCall($fetch->var, new Identifier($method), $args, $fetch->getAttributes()),
		);
	}

	private function hook(ClassReflection $class, string $property, string $kind): ?ReflectionMethod
	{
		$key = $class->getName() . "\0" . $property . "\0" . $kind;
		if (array_key_exists($key, $this->hookMethods)) {
			return $this->hookMethods[$key];
		}

		$native = $class->getNativeReflection();
		if (!$native->hasProperty($property)) {
			return $this->hookMethods[$key] = null;
		}

		$reflection = $native->getProperty($property);

		return $this->hookMethods[$key] = $reflection->hasHooks() ? ($reflection->getHooks()[$kind] ?? null) : null;
	}

	/** `parent::$property::get()` and `::set()` in a hook run the parent's hook of the property. */
	private function parentHook(StaticCall $call, Frame $frame): ?ReflectionMethod
	{
		$fetch = $call->class;
		if (
			!$fetch instanceof StaticPropertyFetch
			|| !$fetch->class instanceof Name
			|| $fetch->class->toLowerString() !== 'parent'
			|| !$fetch->name instanceof Identifier
			|| !$call->name instanceof Identifier
			|| $frame->isFree()
		) {
			return null;
		}

		$parent = $frame->getLexicalClass()->getParentClass();

		return $parent === null ? null : $this->hook($parent, $fetch->name->toString(), $call->name->toLowerString());
	}

	/**
	 * A closure whose body is not read lets what it captured and its `$this` out of sight.
	 *
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private function unreadClosure(Frame $frame, array $states): array
	{
		$out = [];
		foreach ($states as $state) {
			$ids = Values::thisOf($frame, $state);
			foreach ($state->locals($frame->activation()) as $held) {
				$ids += $held;
			}

			$out[] = $ids === [] ? $state : Values::handedOut($ids, $this->hooks->escaped($ids, $frame, $state));
		}

		return $out;
	}

	/**
	 * Whether the call creates a generator not iterated where it is made: it runs nothing there.
	 *
	 * @param ClassMethod|Function_|Closure|ArrowFunction $node
	 */
	private function deferred($node, ?CallLike $call): bool
	{
		return $call !== null
			&& !isset($this->iterated[spl_object_id($call)])
			&& $this->summaries->of($node)->isGenerator();
	}

	/**
	 * The value of a call creating a generator is the generator, not what its body returns.
	 *
	 * @param ClassMethod|Function_|Closure|ArrowFunction $node
	 */
	private function generated(Flow $flow, $node, ?Frame $caller, ?CallLike $call): Flow
	{
		if ($caller === null || $call === null || !$this->summaries->of($node)->isGenerator()) {
			return $flow;
		}

		$out = new Flow();
		foreach ($flow->buckets() as $bucket) {
			foreach ($flow->states($bucket) as $state) {
				$out->add($bucket, $state->withLocal($caller->activation(), ValueId::result($call), []), '');
			}
		}

		return $out;
	}

	/**
	 * `clone($object, [...])`: a clone whose fields are copied from the original's, the properties given replacing the
	 * copy's (into the fields of an object the trace keeps, out of sight otherwise).
	 *
	 * @param list<PathState> $states
	 */
	private function cloneWith(FuncCall $call, Frame $frame, array $states): Flow
	{
		$args = $call->getArgs();
		$out = new Flow();
		foreach ($states as $state) {
			$sources = isset($args[0])
				? Values::allocations(
					Values::of($args[0]->value, $frame, $state, $this->hooks),
				)
				: [];
			$cloned = [];
			foreach ($sources as $source => $_) {
				$cloned[Values::cloneOf($source, $call, $frame)] = true;
			}

			$with = $args[1]->value ?? null;
			$replaced = [];
			if ($with instanceof Expr\Array_) {
				foreach ($with->items as $item) {
					if ($item->key instanceof AstNode\Scalar\String_) {
						$replaced[$item->key->value] = true;
					}
				}
			}

			if (isset($args[0])) {
				$state = Values::copied($call, $args[0]->value, $frame, $state, $this->hooks, $replaced);
			}

			$stored = [];
			if ($with instanceof Expr\Array_ && $cloned !== []) {
				foreach ($with->items as $item) {
					$held = $this->held($item->value, $frame, $state);
					if (!$item->key instanceof AstNode\Scalar\String_) {
						$stored += $held;

						continue;
					}

					foreach ($cloned as $object => $_) {
						$state = $state->withField($object, $item->key->value, $held);
					}
				}
			} elseif ($with !== null) {
				$stored = $this->held($with, $frame, $state);
			}

			if ($stored !== []) {
				$state = $this->hooks->escaped($stored, $frame, $state);
			}

			$out->add(Flow::NEXT, $state->withLocal($frame->activation(), ValueId::result($call), $cloned), '');
		}

		return $out;
	}

	/**
	 * A statement reaching the scope is handed every local's objects, those of the arrays it passes to a scope function
	 * and `$this` for evaluated code; an include what its resolver's answer names, all of them when it is unknown.
	 */
	private function exposedScope(Stmt $stmt, int $access, Frame $frame, PathState $state): PathState
	{
		$every = ($access & ScopeAccess::LOCALS) !== 0;
		$writes = ($access & ScopeAccess::WRITES) !== 0;
		$reach = ($access & ScopeAccess::INCLUDE) !== 0 ? $this->includeReach($stmt, $frame) : null;
		$activation = $frame->activation();
		$ids = [];
		$rewritten = [];
		foreach ($state->locals($activation) as $name => $held) {
			if (strncmp($name, "\0", 1) === 0) {
				continue;
			}

			$included = $reach !== null && $reach->reaches($name);
			if ($every || $included) {
				$ids += $held;
			}

			if ($writes || ($included && $reach->writes($name))) {
				$rewritten[$name] = $held + [ValueId::UNKNOWN => true];
			}
		}

		if (($access & ScopeAccess::THIS) !== 0 || ($reach !== null && $reach->reaches(IncludeAnswer::THIS))) {
			$ids += Values::thisOf($frame, $state);
		}

		foreach (BodyNodes::find(
			[$stmt],
			static fn (AstNode $node): bool => $node instanceof FuncCall,
			true,
		) as $call) {
			if (
				$call instanceof FuncCall
				&& $call->name instanceof Name
				&& in_array(strtolower($call->name->toString()), ScopeAccess::FUNCTIONS, true)
				&& !$call->isPartialFunctionApplication()
			) {
				foreach ($call->getArgs() as $arg) {
					$ids += $this->held($arg->value, $frame, $state);
				}
			}
		}

		if ($ids !== []) {
			$state = Values::handedOut($ids, $this->hooks->exposed($ids, $stmt, $frame, $state));
		}

		foreach ($rewritten as $name => $held) {
			$state = $state->withLocal($activation, $name, $held);
		}

		return $state;
	}

	/** What the includes of the statement reach, whose dependencies the trace reads. */
	private function includeReach(Stmt $stmt, Frame $frame): IncludeReach
	{
		$id = spl_object_id($stmt);
		if (isset($this->includeReaches[$id])) {
			return $this->includeReaches[$id];
		}

		$reach = IncludeReach::of(
			$stmt,
			$frame,
			$this->summaries,
			fn (CallLike $call, int $position, VariableEffects $effects): bool => $this->arguments->byReference(
				$call,
				$position,
				$effects,
				$frame->isFree() ? null : $frame->getLexicalClass(),
				static fn (): ?ClassReflection => null,
				function (string $file): void {
					$this->readFiles[$file] = true;
				},
			),
		);
		foreach ($reach->getDependencies() as $file) {
			$this->readFiles[$file] = true;
		}

		return $this->includeReaches[$id] = $reach;
	}

	/**
	 * The objects a value holds, an array literal's items included.
	 *
	 * @return array<string, true>
	 */
	private function held(Expr $expr, Frame $frame, PathState $state): array
	{
		if (!$expr instanceof Expr\Array_) {
			return Values::of($expr, $frame, $state, $this->hooks);
		}

		$ids = [];
		foreach ($expr->items as $item) {
			$ids += $this->held($item->value, $frame, $state);
		}

		return $ids;
	}

	/**
	 * The clones and includes of a statement, outside the function-likes it declares.
	 *
	 * @return list<Expr>
	 */
	private static function terminable(Stmt $stmt): array
	{
		$found = [];
		$visit = static function (AstNode $node) use (&$visit, &$found): void {
			if (
				$node instanceof Expr\Closure
				|| $node instanceof Expr\ArrowFunction
				|| $node instanceof Function_
				|| $node instanceof Stmt\ClassLike
			) {
				return;
			}

			if (
				$node instanceof Expr\Clone_
				|| $node instanceof Expr\Include_
				|| ($node instanceof FuncCall && $node->name instanceof Name && $node->name->toLowerString() === 'clone')
			) {
				$found[] = $node;
			}

			foreach ($node->getSubNodeNames() as $name) {
				// @phpstan-ignore property.dynamicName
				$sub = $node->$name;
				foreach (is_array($sub) ? $sub : [$sub] as $item) {
					if ($item instanceof AstNode) {
						$visit($item);
					}
				}
			}
		};
		$visit($stmt);

		return $found;
	}

	/**
	 * @param list<Expr> $operations
	 * @return non-empty-list<string|ThrownClass>|null
	 */
	private function thrownAt(array $operations, Frame $frame, PathState $state): ?array
	{
		$hooks = $this->domain;
		assert($hooks instanceof TerminatingOperations);
		foreach ($operations as $operation) {
			$thrown = $hooks->throwsAt($operation, $frame, $state);
			if ($thrown !== null) {
				return $thrown;
			}
		}

		return null;
	}

	/**
	 * The paths running on from a call that never returns leave by an exit (no catch, no finally block) or by a throw of
	 * an unknown class.
	 */
	private static function ended(Flow $flow): Flow
	{
		$flow->addAll(Flow::THROW, $flow->states(Flow::NEXT), '');
		$flow->addAll(Flow::EXIT, $flow->states(Flow::NEXT), '');
		$flow->take(Flow::NEXT);

		return $flow;
	}

	/**
	 * A modelled call handed an object holding a traced value: the calls the model says it makes on the path run first
	 * (their result may become the call's value), any other such object is out of sight from there on.
	 *
	 * @param MethodCall|NullsafeMethodCall|StaticCall $call
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private function handedToModel(ReflectionMethod $target, CallLike $call, Frame $frame, array $states): array
	{
		if ($call->isPartialFunctionApplication()) {
			return $states;
		}

		$escaping = [];
		foreach ($states as $state) {
			$calledBack = [];
			$after = [$state];
			$results = null;
			foreach ($this->hooks->callsBack($target, $call, $frame, $state) as $index => $callBack) {
				[$receiver, $method] = $callBack;
				$arguments = $callBack[2] ?? [];
				$key = spl_object_id($call) . '#' . $index . '#' . $method . '#' . count($arguments);
				if (!isset($this->callbacks[$key]) && $receiver instanceof New_ && $method === '') {
					$this->callbacks[$key] = $receiver;
					$this->callbackCalls[spl_object_id($receiver)] = true;
				} elseif (!isset($this->callbacks[$key])) {
					$args = [];
					foreach ($arguments as $argument) {
						$args[] = new Arg($argument, false, false, $call->getAttributes());
					}

					$this->callbacks[$key] = new MethodCall(
						$receiver,
						new Identifier($method),
						$args,
						$call->getAttributes(),
					);
					$this->callbackCalls[spl_object_id($this->callbacks[$key])] = true;
				}

				$after = $this->callSite(new CallSite($this->callbacks[$key]), $frame, $after)->states(Flow::NEXT);
				$calledBack[spl_object_id($receiver)] = true;
				if (($callBack[3] ?? false) === true) {
					$results[] = $this->callbacks[$key];
				}
			}

			foreach ($after as $calledState) {
				if ($results !== null) {
					$activation = $frame->activation();
					$value = [];
					foreach ($results as $result) {
						$value += $calledState->local($activation, ValueId::result($result));
						$calledState = $calledState->withLocal($activation, ValueId::result($result), []);
					}

					$calledState = $calledState->withLocal($activation, ValueId::result($call), $value);
				}

				$escaping[] = $this->escapingArguments($call, $frame, $calledState, $calledBack);
			}
		}

		return $escaping;
	}

	/**
	 * @param array<int, true> $calledBack
	 */
	private function escapingArguments(CallLike $call, Frame $frame, PathState $state, array $calledBack): PathState
	{
		$holders = [];
		foreach ($call->getArgs() as $arg) {
			if (isset($calledBack[spl_object_id($arg->value)])) {
				continue;
			}

			foreach (Values::of($arg->value, $frame, $state, $this->hooks) as $id => $_) {
				if (Values::holdsFields($id, $this->hooks) && $state->fields($id) !== []) {
					$holders[$id] = true;
				}
			}
		}

		return $holders === [] ? $state : $this->hooks->escaped($holders, $frame, $state);
	}

	/**
	 * An abstract method of the traced object whose implementation the trace does not read runs nothing it sees, but
	 * that implementation is handed $this: what the object's fields hold may have changed.
	 *
	 * @param list<PathState> $states
	 */
	private function unimplemented(ReflectionMethod $target, Frame $frame, array $states): Flow
	{
		$handed = [];
		foreach ($states as $state) {
			$handed[] = Values::handedOut(Values::thisOf($frame, $state), $state);
		}

		return $this->runOn($target, $handed);
	}

	/**
	 * @param list<PathState> $states
	 */
	private function runOn(ReflectionMethod $target, array $states): Flow
	{
		$flow = Flow::of($states);

		return $this->declaresNever($target) ? self::ended($flow) : $flow;
	}

	/**
	 * Whether a model calls the body back: an object it creates is then another one than the same `new` reached by an
	 * ordinary call creates (a factory a lazy read runs, and the same factory called directly).
	 */
	private function calledBack(Frame $frame): bool
	{
		for ($current = $frame; $current !== null; $current = $current->getCaller()) {
			$call = $current->getCall();
			if ($call !== null && isset($this->callbackCalls[spl_object_id($call)])) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<PathState> $states
	 */
	private function construction(New_ $call, Frame $frame, array $states): Flow
	{
		$class = null;
		if ($call->class instanceof Name) {
			$name = $call->class->toString();
			$lower = strtolower($name);
			if ($lower === 'self' || $lower === 'static') {
				$class = $lower === 'self' ? $frame->getLexicalClass() : $frame->getEntryClass();
			} elseif ($lower === 'parent') {
				$class = $frame->getLexicalClass()->getParentClass();
			} elseif ($this->reflectionProvider->hasClass($name)) {
				$class = $this->reflectionProvider->getClass($name);
			}
		}

		if ($class === null) {
			return $this->opaque($call, OpaqueCall::UNRESOLVED, null, self::handedBy($call, $frame), $frame, $states);
		}

		$id = ValueId::allocation(
			$class->getName(),
			$frame->getFile(),
			$call->getStartFilePos(),
			$this->calledBack($frame),
			$frame,
		);
		$object = [$id => true];
		$allocated = [];
		$untraced = [];
		foreach ($states as $state) {
			$domainObject = $this->hooks->allocation($call, $class, $id, $frame, $state);
			if ($domainObject === null) {
				$untraced[] = $state;
			} else {
				$allocated[] = Values::created($id, $domainObject)
					->withLocal($frame->activation(), ValueId::result($call), $object);
			}
		}

		$constructor = $class->getNativeReflection()->getConstructor();
		if ($constructor === null) {
			$out = Flow::of($untraced);
			$out->addAll(Flow::NEXT, $allocated, self::reasonFor($frame));

			return $out;
		}

		[$handing, $passing] = $this->handing($call, $frame, $untraced);
		$out = Flow::of($passing);
		foreach ($handing as $state) {
			$allocated[] = Values::created($id, $state)->withLocal(
				$frame->activation(),
				ValueId::result($call),
				$object,
			);
		}

		if ($allocated !== []) {
			$out->absorb(
				$this->dispatch($constructor, $call, $frame, $allocated, $class, true, $call),
				self::reasonFor($frame),
			);
		}

		return $out;
	}

	/**
	 * A closure handed to a call may run there, later, or never: its body runs as an arm the path may skip.
	 *
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private function closureArms(CallLike $call, Frame $frame, array $states): array
	{
		if ($call->isPartialFunctionApplication()) {
			return $states;
		}

		$reason = sprintf('in a callback %s passes to a call, which may not run it', $frame->label());
		foreach ($call->getArgs() as $position => $arg) {
			$closure = $arg->value;
			if (!$closure instanceof Closure && !$closure instanceof ArrowFunction) {
				continue;
			}

			if ($states !== [] && $this->rebinds($call, $arg, (int) $position, $frame, $states[0])) {
				$states = $this->rebound($closure, $frame, $states);

				continue;
			}

			$flow = $this->invokeClosure($closure, $frame->getLexicalClass(), $frame->getFile(), $states, $frame);
			$joined = Flow::of($states);
			foreach ($flow->buckets() as $bucket) {
				$joined->addAll(Flow::NEXT, self::runningOn($flow->states($bucket)), $reason);
			}

			$states = $joined->states(Flow::NEXT);
		}

		return $states;
	}

	/**
	 * @param list<Expr> $handed
	 * @param list<PathState> $states
	 * @param OpaqueCall::* $reason
	 */
	private function opaque(
		CallLike $call,
		string $reason,
		?string $callee,
		array $handed,
		Frame $frame,
		array $states
	): Flow
	{
		$states = $this->passedByReference($call, $frame, $states);
		if ($handed === []) {
			return Flow::of($states);
		}

		$opaque = new OpaqueCall($call, $reason, $callee, $handed);
		$flow = new Flow();
		foreach ($states as $state) {
			if ($reason !== OpaqueCall::UNBOUND && !$this->hooks->handsOver($call, $frame, $state)) {
				$flow->add(Flow::NEXT, $state, '');

				continue;
			}

			$reached = Values::handedObjects($handed, $frame, $state, $this->hooks);
			[$released, $state, $hidden] = $this->releasedHanded($handed, $frame, $state);
			$state = Values::handedOut($reached, $this->hooks->opaqueCall(
				$hidden === [] ? $opaque : new OpaqueCall($call, $reason, $callee, $released),
				$frame,
				$state,
			));
			foreach ($hidden as $name) {
				$state = $state->withLocal($frame->activation(), $name, []);
			}

			$flow->add(Flow::NEXT, $state, '');
		}

		return $flow;
	}

	/**
	 * A local a call whose body is not read takes by reference, by the callee's declaration, may hold any object after
	 * the call.
	 *
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private function passedByReference(CallLike $call, Frame $frame, array $states): array
	{
		if ($call->isPartialFunctionApplication()) {
			return $states; // @codeCoverageIgnore a first-class callable creates a closure and is no call site
		}

		$effects = null;
		$activation = $frame->activation();
		foreach (array_values($call->getArgs()) as $position => $arg) {
			$value = $arg->value;
			if (!$value instanceof Variable || !is_string($value->name) || $value->name === 'this') {
				continue;
			}

			$effects ??= VariableEffects::of($frame->getNode());
			$declared = $this->arguments->declared(
				$call,
				$position,
				$effects,
				$frame->isFree() ? null : $frame->getLexicalClass(),
				fn (Expr $receiver): ?ClassReflection => $this->receiverClassOf($receiver, $frame),
				function (string $file): void {
					$this->readFiles[$file] = true;
				},
			);
			if ($declared !== true) {
				continue;
			}

			foreach ($states as $index => $state) {
				$states[$index] = $state->withLocal(
					$activation,
					$value->name,
					$state->local($activation, $value->name) + [ValueId::UNKNOWN => true],
				);
			}
		}

		return $states;
	}

	/** The class of a receiver, `$this` by the entry class. */
	private function receiverClassOf(Expr $receiver, Frame $frame): ?ClassReflection
	{
		return $receiver instanceof Variable && $receiver->name === 'this' && !$frame->isFree()
			? $frame->getEntryClass()
			: $this->hooks->receiverClass($receiver, $frame);
	}

	/**
	 * Everything a call whose body is not read is handed: its receiver ($this for a call on self, static or
	 * parent), its callee value, its arguments.
	 *
	 * @return list<Expr>
	 */
	private static function handedBy(CallLike $call, Frame $frame): array
	{
		$handed = [];
		if ($call instanceof MethodCall || $call instanceof NullsafeMethodCall) {
			$handed[] = $call->var;
		} elseif ($call instanceof StaticCall) {
			if ($call->class instanceof Expr) {
				$handed[] = $call->class;
			} elseif (!$frame->isFree()
				&& in_array(strtolower($call->class->toString()), ['self', 'static', 'parent'], true)) {
				$handed[] = new Variable('this', $call->getAttributes());
			}
		} elseif (($call instanceof FuncCall || $call instanceof New_) && !self::isNamed($call)) {
			$callee = $call instanceof FuncCall ? $call->name : $call->class;
			if ($callee instanceof Expr) {
				$handed[] = $callee;
			}
		}

		if (!$call->isPartialFunctionApplication()) {
			foreach ($call->getArgs() as $arg) {
				$handed[] = $arg->value;
			}
		}

		return $handed;
	}

	/**
	 * @param FuncCall|New_ $call
	 */
	private static function isNamed(CallLike $call): bool
	{
		return $call instanceof FuncCall ? $call->name instanceof Name : $call->class instanceof Name;
	}

	/**
	 * The arguments an entered body does not bind to a parameter it traces: passed by reference, collected by a
	 * variadic parameter, unpacked, or past the parameters of a body that may read them (`func_get_args()`).
	 *
	 * @param ClassMethod|Function_|Closure|ArrowFunction $node
	 * @return list<Expr>
	 */
	private static function unboundArguments(CallLike $call, $node): array
	{
		if ($call->isPartialFunctionApplication()) {
			return [];
		}

		$byPosition = [];
		$byName = [];
		foreach ($node->params as $position => $param) {
			$unbound = $param->byRef || $param->variadic;
			$byPosition[$position] = [$unbound, $param->variadic];
			if ($param->var instanceof Variable && is_string($param->var->name)) {
				$byName[$param->var->name] = $unbound;
			}
		}

		$unbound = [];
		$readsPast = null;
		$last = $byPosition[count($byPosition) - 1] ?? null;
		foreach ($call->getArgs() as $position => $arg) {
			$variable = $arg->value instanceof Variable && is_string($arg->value->name) && $arg->value->name !== 'this';
			$parameter = $arg->name === null ? ($byPosition[$position] ?? null) : null;
			if ($variable && !$arg->unpack && $parameter !== null && !$parameter[1]) {
				continue;
			}

			if ($arg->unpack) {
				$unbound[] = $arg->value;

				continue;
			}

			if ($arg->name !== null) {
				if ($byName[$arg->name->toString()] ?? ($last !== null && $last[1])) {
					$unbound[] = $arg->value;
				}

				continue;
			}

			$parameter = $byPosition[$position] ?? ($last !== null && $last[1] ? $last : null);
			if ($parameter === null ? $readsPast ??= self::mayReadItsArguments($node) : $parameter[0]) {
				$unbound[] = $arg->value;
			}
		}

		return $unbound;
	}

	/**
	 * Whether the body may read an argument no parameter binds: it names a function returning its arguments
	 * (`func_get_args()`, `func_get_arg()`, `debug_backtrace()`), not counting nested function bodies.
	 *
	 * @param ClassMethod|Function_|Closure|ArrowFunction $node
	 */
	private static function mayReadItsArguments($node): bool
	{
		$reads = false;
		$visit = static function (AstNode $node) use (&$visit, &$reads): void {
			if (
				$reads
				|| $node instanceof Expr\Closure
				|| $node instanceof Expr\ArrowFunction
				|| $node instanceof Function_
				|| $node instanceof Stmt\ClassLike
			) {
				return;
			}

			$name = $node instanceof String_ ? strtolower($node->value) : null;
			if ($node instanceof Name) {
				$name = $node->toLowerString();
			}

			if (in_array($name, ['func_get_args', 'func_get_arg', 'debug_backtrace'], true)) {
				$reads = true;

				return;
			}

			foreach ($node->getSubNodeNames() as $name) {
				// @phpstan-ignore property.dynamicName
				$sub = $node->$name;
				foreach (is_array($sub) ? $sub : [$sub] as $item) {
					if ($item instanceof AstNode) {
						$visit($item);
					}
				}
			}
		};
		foreach ($node instanceof ArrowFunction ? [$node->expr] : $node->getStmts() ?? [] as $statement) {
			$visit($statement);
		}

		return $reads;
	}

	/**
	 * @param list<PathState> $states
	 * @param OpaqueCall::*|null $refusal
	 * @param array<int, array<string, true>> $parameters
	 */
	private function enter(
		ReflectionMethod $target,
		string $file,
		array $states,
		?Frame $caller,
		?CallLike $call,
		ClassReflection $entryClass,
		bool $foreign,
		?Expr $receiver,
		?string &$refusal,
		array $parameters = []
	): ?Flow
	{
		$standing = $file;
		$model = $this->summaries->modelOf($target);
		if ($model !== null) {
			[$file, $node] = $model;
		} else {
			$startLine = $target->getStartLine();
			$class = $target->getDeclaringClass()->getName();
			$node = $startLine === false
				? null
				: $this->summaries->methodNode($file, $startLine, $target->getName(), $class)
					?? $this->summaries->methodNode($file, $startLine, CallResolver::bodyName($target), $class);
		}

		if ($node === null || $node->stmts === null) {
			$refusal = OpaqueCall::UNREADABLE;

			return null;
		}

		$key = Frame::bodyKey($file, $node);

		if (in_array($key, $this->stack, true)) {
			if ($this->recorder !== null) {
				$this->recorder->recursionCut(self::methodLabel($target), $call);
			}

			return Flow::of($states);
		}

		if ($this->deferred($node, $call)) {
			$refusal = OpaqueCall::DEFERRED;

			return null;
		}

		if ($this->summaries->of($node)->jumps()) {
			$refusal = OpaqueCall::UNREADABLE;

			return null;
		}

		$vendor = !$this->boundary->isFirstParty($standing);
		if (!$this->withinBudget($vendor)) {
			$refusal = OpaqueCall::LIMIT;

			return null;
		}

		$declaringName = $target->getDeclaringClass()->getName();
		$lexical = $this->reflectionProvider->hasClass($declaringName)
			? $this->reflectionProvider->getClass($declaringName)
			: $entryClass;

		if (!$foreign) {
			$this->entered[self::methodKey($declaringName, $target->getName())] = true;
			if ($caller !== null && $call !== null && $caller->getKey() !== $key) {
				$this->called[self::methodKey($declaringName, $target->getName())] = true;
			}
		}

		$this->readFiles[$file] = true;

		$frame = new Frame(
			$entryClass,
			$lexical,
			$target->getName(),
			$file,
			$key,
			$node,
			$caller,
			$call,
			null,
			$foreign,
			null,
			$standing,
		);
		if ($this->recorder !== null) {
			$this->recorder->entered($frame, $model === null ? null : $file);
		}

		$entering = $this->bound($frame, $caller, $receiver, $states);
		foreach ($parameters as $position => $ids) {
			$param = $node->params[$position] ?? null;
			if ($param === null || !$param->var instanceof Variable || !is_string($param->var->name)) {
				continue;
			}

			foreach ($entering as $index => $state) {
				$entering[$index] = $state->withLocal($frame->activation(), $param->var->name, $ids);
			}
		}

		$flow = $this->leaving(
			$this->body($frame, $key, $vendor, $entering),
			$frame,
			$caller,
			$call,
		);

		$out = self::returning($this->generated($flow, $node, $caller, $call), self::reasonFor($frame));
		if ($this->declaresNever($target)) {
			$out = self::ended($out);
		}

		return $caller === null || $call === null ? $out : $this->unbound($out, $call, $node, $caller);
	}

	/**
	 * The locals a body starts with on each path: its parameters hold what the caller's arguments hold (a promoted
	 * constructor parameter is stored into its field too), a foreign body's $this what its receiver holds in the caller.
	 *
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private function bound(Frame $frame, ?Frame $caller, ?Expr $receiver, array $states): array
	{
		$node = $frame->getNode();
		$activation = $frame->activation();
		if ($caller === null) {
			return self::entered($node->params, $activation, $states);
		}

		$bound = [];
		foreach ($states as $state) {
			$entering = $state;
			if ($frame->isForeign() && $receiver !== null) {
				$entering = $entering->withLocal(
					$activation,
					ValueId::THIS,
					Values::of($receiver, $caller, $state, $this->hooks),
				);
			}

			foreach ($node->params as $param) {
				assert($param->var instanceof Variable && is_string($param->var->name));
				$argument = $frame->boundParameter($param->var->name, $param->byRef);
				if ($argument === null || $argument[1] !== $caller) {
					continue;
				}

				$ids = self::mayHoldObject($param)
					? Values::stored($argument[0], Values::of($argument[0], $caller, $state, $this->hooks))
					: Values::of($argument[0], $caller, $state, $this->hooks);
				$entering = $entering->withLocal($activation, $param->var->name, $ids);
				if ($param->flags === 0 || $ids === []) {
					continue;
				}

				foreach (Values::thisOf($frame, $entering) as $object => $_) {
					if ($object === ValueId::ENTRY || Values::holdsFields($object, $this->hooks)) {
						$entering = $entering->withField($object, $param->var->name, $ids);
					}
				}
			}

			$bound[] = $entering;
		}

		return $bound;
	}

	/**
	 * The locals a body entered without a call starts with: each parameter that may hold an object holds one the trace
	 * does not know.
	 *
	 * @param array<AstNode\Param> $params
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private static function entered(array $params, string $activation, array $states): array
	{
		foreach ($params as $param) {
			if (!$param->var instanceof Variable || !is_string($param->var->name) || !self::mayHoldObject($param)) {
				continue;
			}

			foreach ($states as $index => $state) {
				$states[$index] = $state->withLocal($activation, $param->var->name, [ValueId::UNKNOWN => true]);
			}
		}

		return $states;
	}

	private static function mayHoldObject(AstNode\Param $param): bool
	{
		return !$param->variadic && self::typeMayHoldObject($param->type);
	}

	/**
	 * @param Identifier|Name|AstNode\ComplexType|null $type
	 */
	private static function typeMayHoldObject(?AstNode $type): bool
	{
		if ($type instanceof AstNode\NullableType) {
			return self::typeMayHoldObject($type->type);
		}

		if ($type instanceof AstNode\UnionType || $type instanceof AstNode\IntersectionType) {
			foreach ($type->types as $member) {
				if (self::typeMayHoldObject($member)) {
					return true;
				}
			}

			return false;
		}

		return !$type instanceof Identifier
			|| !in_array(
				$type->toLowerString(),
				['array', 'bool', 'false', 'float', 'int', 'never', 'null', 'string', 'true', 'void'],
				true,
			);
	}

	/** The paths leaving a body drop its locals; what a returning path's body returned is the result of the call. */
	private function leaving(Flow $flow, Frame $frame, ?Frame $caller, ?CallLike $call): Flow
	{
		$activation = $frame->activation();
		$written = $caller === null || $call === null ? [] : self::referencedArguments($frame);
		$callerActivation = $caller === null ? '' : $caller->activation();
		$out = new Flow();
		foreach ($flow->buckets() as $bucket) {
			foreach ($flow->states($bucket) as $state) {
				$returned = $bucket === Flow::RETURN ? $state->local($activation, ValueId::RETURNED) : [];
				$items = $bucket === Flow::RETURN
					? Values::itemsOf(ValueId::RETURNED, $activation, $state)
					: null;
				if ($this->observer !== null) {
					$this->observer->left($frame, $state, $bucket === Flow::NEXT || $bucket === Flow::RETURN);
				}

				foreach ($written as $parameter => $argument) {
					$state = $state->withLocal($callerActivation, $argument, $state->local($activation, $parameter));
				}

				$state = $this->capturedAtExit($frame, $state)->withoutActivation($activation);
				if ($returned !== [] && $caller !== null && $call !== null) {
					$state = $state->withLocal($caller->activation(), ValueId::result($call), $returned);
				} elseif ($returned !== []) {
					$state = $this->returnedOutside($returned, $frame, $state);
				}

				if ($items !== null) {
					$state = $this->returnedItems($items, $frame, $caller, $call, $state);
				}

				$out->add($bucket, $state, '');
			}
		}

		return $out;
	}

	/**
	 * The by-reference parameters of a body entered through a call that the call binds to a local of the caller:
	 * what the body leaves in the parameter is what the local holds after the call.
	 *
	 * @return array<string, string>
	 */
	private static function referencedArguments(Frame $frame): array
	{
		$written = [];
		foreach ($frame->getNode()->params as $param) {
			if (
				!$param->byRef
				|| $param->variadic
				|| !$param->var instanceof Variable
				|| !is_string($param->var->name)
			) {
				continue;
			}

			$argument = $frame->boundParameter($param->var->name, true);
			if (
				$argument !== null
				&& $argument[1] === $frame->getCaller()
				&& $argument[0] instanceof Variable
				&& is_string($argument[0]->name)
				&& $argument[0]->name !== 'this'
			) {
				$written[$param->var->name] = $argument[0]->name;
			}
		}

		return $written;
	}

	/**
	 * An array whose items the trace keeps (ArrayLocals) returned to a call whose result is destructured or kept is
	 * handed to it by key; returned anywhere else, its items are out of sight.
	 *
	 * @param array{array<string, true>, array<array-key, array<string, true>>} $items
	 */
	private function returnedItems(
		array $items,
		Frame $frame,
		?Frame $caller,
		?CallLike $call,
		PathState $state
	): PathState
	{
		if ($caller !== null && $call !== null && ArrayLocals::isConsumed($caller->getNode(), $call)) {
			return Values::withItems(ValueId::result($call), $items, $caller->activation(), $state);
		}

		$held = [];
		foreach ($items[1] as $ids) {
			$held += $ids;
		}

		unset($held[ValueId::ENTRY], $held[ValueId::UNKNOWN]);

		return $held === [] ? $state : $this->hooks->escaped($held, $frame, $state);
	}

	/**
	 * An object holding a traced value that a body returns to a caller the trace does not read is out of sight.
	 *
	 * @param array<string, true> $returned
	 */
	private function returnedOutside(array $returned, Frame $frame, PathState $state): PathState
	{
		$holders = [];
		foreach ($returned as $id => $_) {
			if ((ValueId::isHolder($id) || Values::holdsFields($id, $this->hooks)) && $state->fields($id) !== []) {
				$holders[$id] = true;
			}
		}

		return $holders === [] ? $state : $this->hooks->escaped($holders, $frame, $state);
	}

	/**
	 * A closure starts with what it captures from the frame it is written in and that frame's $this. One created on the
	 * path holds by value what the frame held where it was created, by reference what the frame's variable holds while
	 * the frame runs, else what the frame left in it. One written in a frame the trace is not running (an event handler
	 * appended elsewhere) holds by value what the writes reaching its creation may have left in the variable, by
	 * reference what any write of the frame's body may leave.
	 *
	 * @param Closure|ArrowFunction $closure
	 * @param string|null $id the callable value the path created; null for a closure the trace did not see created
	 * @param list<PathState> $states
	 * @param array<string, array<string, true>> $held what the variables of a frame the trace is not running hold
	 * @return list<PathState>
	 */
	private function captured(
		$closure,
		?string $id,
		Frame $frame,
		Frame $enclosing,
		array $states,
		array $held = []
	): array
	{
		$activation = $frame->activation();
		$outer = $enclosing->activation();
		$live = isset($this->live[$outer]);
		$captures = self::captures($closure);
		$bound = [];
		foreach ($states as $state) {
			$entering = $state;
			if ($id !== null) {
				foreach ($captures as $name => $byReference) {
					$ids = $state->field($id, $byReference ? $name : Values::HELD . $name);
					if ($byReference && $live) {
						$ids += $state->local($outer, $name);
					}

					$entering = $entering->withLocal($activation, $name, $ids);
				}

				$bound[] = $frame->isForeign()
					? $entering->withLocal($activation, ValueId::THIS, $state->field($id, self::BOUND))
					: $entering;

				continue;
			}

			if ($frame->isForeign()) {
				$entering = $entering->withLocal(
					$activation,
					ValueId::THIS,
					$held[ValueId::THIS] ?? $state->local($outer, ValueId::THIS),
				);
			}

			foreach ($captures as $name => $byReference) {
				$entering = $entering->withLocal(
					$activation,
					$name,
					$live
						? $state->local($outer, $name)
						: $held[$name] ?? $this->environment($enclosing, $closure, $name, $byReference, $state),
				);
			}

			$bound[] = $entering;
		}

		return $bound;
	}

	/**
	 * What a variable a closure captures may hold, of a frame the trace is not running: by value what the writes
	 * reaching the closure's creation leave, by reference what any write of the body leaves.
	 *
	 * @param Closure|ArrowFunction $closure
	 * @return array<string, true>
	 */
	private function environment(
		Frame $frame,
		$closure,
		string $name,
		bool $byReference,
		PathState $state
	): array
	{
		[$joined, $writes] = $this->environments[$frame->activation()] ??= $this->writesOf($frame, $state);
		$reaching = $byReference ? null : self::reachingCreation($frame, $closure, $name);
		if ($reaching === null) {
			return $joined[$name] ?? [];
		}

		$ids = [];
		foreach ($writes as [$written, $variable, $assigned]) {
			if ($written === $name && isset($reaching[$variable])) {
				$ids += $assigned;
			}
		}

		return $ids;
	}

	/**
	 * @return array{array<string, array<string, true>>, list<array{string, int, array<string, true>}>} what each
	 *     variable may hold after any assignment of the body, and each assignment with what it may assign
	 */
	private function writesOf(Frame $frame, PathState $state): array
	{
		$activation = $frame->activation();
		$node = $frame->getNode();
		$assigns = [];
		foreach (BodyNodes::find(
			$node instanceof ArrowFunction ? [$node->expr] : ($node->stmts ?? []),
			static fn (AstNode $candidate): bool => $candidate instanceof Assign
				&& $candidate->var instanceof Variable
				&& is_string($candidate->var->name),
		) as $assign) {
			if ($assign instanceof Assign && $assign->var instanceof Variable && is_string($assign->var->name)) {
				$assigns[] = [$assign->var->name, $assign];
			}
		}

		$environment = [];
		do {
			$probe = $state->withoutActivation($activation);
			foreach ($environment as $name => $ids) {
				$probe = $probe->withLocal($activation, $name, $ids);
			}

			$grew = false;
			$writes = [];
			foreach ($assigns as [$name, $assign]) {
				$held = $environment[$name] ?? [];
				$assigned = Values::of($assign, $frame, $probe, $this->hooks);
				$writes[] = [$name, spl_object_id($assign->var), $assigned];
				$joined = $held + $assigned;
				if (count($joined) !== count($held)) {
					$environment[$name] = $joined;
					$grew = true;
				}
			}
		} while ($grew);

		return [$environment, $writes];
	}

	/**
	 * The variables of the writes of a variable that may be the last before the closure is created.
	 *
	 * @param Closure|ArrowFunction $closure
	 * @return array<int, true>|null by the written variable node's object id; null when other writes may reach too
	 */
	private static function reachingCreation(Frame $frame, $closure, string $name): ?array
	{
		$flow = VariableEffects::of($frame->getNode())->flow();
		if ($flow->isOpen() || !$flow->knows($closure)) {
			return null;
		}

		$reaching = $flow->reachingWrites($closure, $name);
		if ($reaching->getPartial() !== []) {
			return null;
		}

		$variables = [];
		foreach ($reaching->getEffects() as $effect) {
			$variable = $effect->getVariable();
			if ($variable !== null) {
				$variables[spl_object_id($variable)] = true;
			}
		}

		return $variables;
	}

	/**
	 * What a closure assigns to a variable it captures by reference is what the enclosing frame's variable holds after.
	 *
	 * @param Closure|ArrowFunction $closure
	 */
	private static function capturedBack($closure, Frame $frame, Frame $enclosing, Flow $flow): Flow
	{
		if (!$closure instanceof Closure) {
			return $flow;
		}

		$byReference = [];
		foreach ($closure->uses as $use) {
			if ($use->byRef && is_string($use->var->name)) {
				$byReference[] = $use->var->name;
			}
		}

		if ($byReference === []) {
			return $flow;
		}

		$out = new Flow();
		foreach ($flow->buckets() as $bucket) {
			foreach ($flow->states($bucket) as $state) {
				foreach ($byReference as $name) {
					$state = $state->withLocal(
						$enclosing->activation(),
						$name,
						$state->local($frame->activation(), $name),
					);
				}

				$out->add($bucket, $state, '');
			}
		}

		return $out;
	}

	/**
	 * @param list<PathState> $states
	 */
	private function body(Frame $frame, string $key, bool $vendor, array $states): Flow
	{
		$this->stack[] = $key;
		$this->vendorStack[] = $vendor;
		$this->bodiesEntered += count($states);
		$this->bodyEntries++;
		$activation = $frame->activation();
		$this->live[$activation] = ($this->live[$activation] ?? 0) + 1;
		if ($vendor) {
			$this->vendorEntries++;
		}

		try {
			return $this->program($this->summaries->of($frame->getNode())->getProgram(), $frame, $states);
		} finally {
			array_pop($this->stack);
			array_pop($this->vendorStack);
			$this->live[$activation]--;
			if ($this->live[$activation] === 0) {
				unset($this->live[$activation]);
			}
		}
	}

	private function withinBudget(bool $vendor): bool
	{
		if (count($this->stack) >= self::MAX_DEPTH || !$this->withinEntries()) {
			return false;
		}

		if (!$vendor) {
			return true;
		}

		$depth = 0;
		foreach ($this->vendorStack as $isVendor) {
			$depth += $isVendor ? 1 : 0;
		}

		return $depth < self::MAX_VENDOR_DEPTH && $this->vendorEntries < self::MAX_VENDOR_ENTRIES;
	}

	private function withinEntries(): bool
	{
		if ($this->bodyEntries < self::MAX_BODY_ENTRIES) {
			return true;
		}

		if ($this->spent === null) {
			$this->spent = sprintf('the trace entered %d bodies', self::MAX_BODY_ENTRIES);
			if ($this->domain instanceof BudgetListener) {
				$this->domain->budgetSpent($this->spent);
			}

			if ($this->recorder instanceof BudgetListener && $this->recorder !== $this->domain) {
				$this->recorder->budgetSpent($this->spent);
			}
		}

		return false;
	}

	/**
	 * Why the trace stopped following calls before its end.
	 *
	 * @return string|null null while it follows them
	 */
	public function getSpent(): ?string
	{
		return $this->spent;
	}

	/**
	 * What the entered body cannot see of its arguments may have changed when it returns.
	 *
	 * @param ClassMethod|Function_|Closure|ArrowFunction $node
	 */
	private function unbound(Flow $flow, CallLike $call, $node, Frame $caller): Flow
	{
		$handed = self::unboundArguments($call, $node);
		if ($handed === []) {
			return $flow;
		}

		$opaque = new OpaqueCall($call, OpaqueCall::UNBOUND, null, $handed);
		$out = new Flow();
		foreach ($flow->buckets() as $bucket) {
			foreach ($flow->states($bucket) as $state) {
				$reached = Values::handedObjects($handed, $caller, $state, $this->hooks);
				$out->add(
					$bucket,
					Values::handedOut($reached, $this->hooks->opaqueCall($opaque, $caller, $state)),
					'',
				);
			}
		}

		return $out;
	}

	/**
	 * @param list<PathState> $states
	 */
	private function functionCall(FuncCall $call, Frame $frame, array $states): Flow
	{
		if (!$call->name instanceof Name) {
			return $this->runCallableValue(
				$call->name,
				$call,
				$call->getArgs(),
				true,
				sprintf('in a callable %s calls, which may be another one', $frame->label()),
				$frame,
				$states,
			);
		}

		if ($call->name->toLowerString() === 'clone' && !$call->isPartialFunctionApplication()) {
			return $this->cloneWith($call, $frame, $states);
		}

		$word = ModelVocabulary::of($call->name);
		if ($word !== null) {
			return $this->opaque(
				$call,
				OpaqueCall::UNREADABLE,
				null,
				$word === ModelVocabulary::UNREAD ? self::handedBy($call, $frame) : [],
				$frame,
				$states,
			);
		}

		$function = $this->resolveFunction($call);
		if (in_array(
			strtolower($function === null ? $call->name->toString() : $function->getName()),
			self::ANALYSIS_ONLY_FUNCTIONS,
			true,
		)) {
			return Flow::of($states);
		}

		if ($function === null) {
			return $this->opaque($call, OpaqueCall::UNRESOLVED, null, self::handedBy($call, $frame), $frame, $states);
		}

		if ($function->getFileName() === null && !$call->isPartialFunctionApplication()) {
			$userFunction = $this->userFunction($function, $call, $frame, $states);
			if ($userFunction !== null) {
				return $userFunction;
			}

			$states = $this->keptCallables($function->getVariants()[0]->getParameters(), false, $call, $frame, $states);
		}

		$file = $function->getFileName();
		$label = $function->getName() . '()';
		if ($file !== null && $this->boundary->isFirstParty($file)) {
			$node = $this->summaries->functionNode($file, $function->getName());
			$refusal = null;
			$flow = $node === null
				? null
				: $this->enterFunction($function->getName(), $file, $node, $states, $frame, $call, $refusal);

			return $flow ?? $this->opaque(
				$call,
				$refusal ?? OpaqueCall::UNREADABLE,
				$label,
				self::handedBy($call, $frame),
				$frame,
				$states,
			);
		}

		[$states, $passing] = $this->handing($call, $frame, $states);
		$out = Flow::of($passing);
		if ($states !== []) {
			$out->absorb(
				$this->foreignFunction($function, $call, $file, $label, $frame, $states),
				self::reasonFor($frame),
			);
		}

		return self::returnsNever($function) ? self::ended($out) : $out;
	}

	/**
	 * @param list<PathState> $states
	 */
	private function foreignFunction(
		FunctionReflection $function,
		FuncCall $call,
		?string $file,
		string $label,
		Frame $frame,
		array $states
	): Flow
	{
		if ($file === null) {
			return $this->opaque(
				$call,
				OpaqueCall::UNREADABLE,
				$label,
				$this->nativeHanded($function, $call, $frame),
				$frame,
				$states,
			);
		}

		$node = $this->boundary->isReadable($file) ? $this->summaries->functionNode($file, $function->getName()) : null;
		$refusal = null;
		$flow = $node === null
			? null
			: $this->enterFunction($function->getName(), $file, $node, $states, $frame, $call, $refusal);

		return $flow ?? $this->opaque(
			$call,
			$refusal ?? OpaqueCall::UNREADABLE,
			$label,
			self::handedBy($call, $frame),
			$frame,
			$states,
		);
	}

	/**
	 * An internal function changes what it is handed only through a parameter taken by reference or a callable
	 * it runs; one taking a callable may hand any of its arguments to it.
	 *
	 * @return list<Expr>
	 */
	private function nativeHanded(FunctionReflection $function, FuncCall $call, Frame $frame): array
	{
		$parameters = $function->getVariants()[0]->getParameters();
		foreach ($parameters as $parameter) {
			if (TypeCombinator::removeNull($parameter->getType())->isCallable()->yes()) {
				return self::handedBy($call, $frame);
			}
		}

		$handed = [];
		foreach ($call->getArgs() as $position => $arg) {
			$parameter = $arg->name === null ? ($parameters[$position] ?? null) : null;
			if ($arg->name !== null) {
				foreach ($parameters as $candidate) {
					$parameter = $candidate->getName() === $arg->name->toString() ? $candidate : $parameter;
				}
			}

			$parameter ??= $parameters !== [] && $parameters[count($parameters) - 1]->isVariadic()
				? $parameters[count($parameters) - 1]
				: null;
			if ($arg->unpack || ($parameter !== null && !$parameter->passedByReference()->no())) {
				$handed[] = $arg->value;
			}
		}

		return $handed;
	}

	/**
	 * A method of an internal class changes what it is handed through a by-reference parameter or a callable it runs,
	 * or by keeping it, except a reflection object that only reads (REFLECTION_WRITES).
	 *
	 * @param MethodCall|NullsafeMethodCall|StaticCall|New_ $call
	 * @return list<Expr>
	 */
	private static function internalHanded(ReflectionMethod $target, CallLike $call, Frame $frame): array
	{
		$reflection = strncmp($target->getDeclaringClass()->getName(), 'Reflection', 10) === 0
			&& !in_array(strtolower($target->getName()), self::REFLECTION_WRITES, true);
		$parameters = $target->getParameters();
		foreach ($parameters as $parameter) {
			$type = $parameter->getType();
			$names = [];
			foreach ($type instanceof ReflectionUnionType ? $type->getTypes() : [$type] as $member) {
				if ($member instanceof ReflectionNamedType) {
					$names[] = $member->getName();
				}
			}

			if (in_array('callable', $names, true) || in_array('Closure', $names, true)) {
				return self::handedBy($call, $frame);
			}
		}

		if (!$reflection) {
			return $call instanceof New_ ? self::handedBy($call, $frame) : self::argumentsOf($call);
		}

		$handed = [];
		$last = $parameters[count($parameters) - 1] ?? null;
		foreach ($call->getArgs() as $position => $arg) {
			$parameter = $parameters[$position] ?? ($last !== null && $last->isVariadic() ? $last : null);
			if ($arg->unpack || ($parameter !== null && $parameter->isPassedByReference())) {
				$handed[] = $arg->value;
			}
		}

		return $handed;
	}

	/**
	 * @return list<Expr>
	 */
	private static function argumentsOf(CallLike $call): array
	{
		$arguments = [];
		if (!$call->isPartialFunctionApplication()) {
			foreach ($call->getArgs() as $arg) {
				$arguments[] = $arg->value;
			}
		}

		return $arguments;
	}

	private function resolveFunction(FuncCall $call): ?FunctionReflection
	{
		$name = $call->name;
		if (!$name instanceof Name) {
			return null;
		}

		$candidates = [];
		$namespaced = $name->getAttribute('namespacedName');
		if ($namespaced instanceof Name) {
			$candidates[] = new FullyQualified($namespaced->toString());
		}

		$candidates[] = new FullyQualified($name->toString());
		foreach ($candidates as $candidate) {
			if ($this->reflectionProvider->hasFunction($candidate, null)) {
				return $this->reflectionProvider->getFunction($candidate, null);
			}
		}

		return null;
	}

	/**
	 * @param list<PathState> $states
	 * @param OpaqueCall::*|null $refusal
	 */
	private function enterFunction(
		string $name,
		string $file,
		Function_ $node,
		array $states,
		?Frame $caller,
		?CallLike $call,
		?string &$refusal
	): ?Flow
	{
		$key = Frame::bodyKey($file, $node);
		if (in_array($key, $this->stack, true)) {
			if ($this->recorder !== null) {
				$this->recorder->recursionCut($name . '()', $call);
			}

			return Flow::of($states);
		}

		if ($this->deferred($node, $call)) {
			$refusal = OpaqueCall::DEFERRED;

			return null;
		}

		if ($this->summaries->of($node)->jumps()) {
			$refusal = OpaqueCall::UNREADABLE;

			return null;
		}

		$vendor = !$this->boundary->isFirstParty($file);
		if (!$this->withinBudget($vendor)) {
			$refusal = OpaqueCall::LIMIT;

			return null;
		}

		$this->entered[self::functionKey($name)] = true;
		if ($caller !== null && $call !== null) {
			$this->called[self::functionKey($name)] = true;
		}

		$this->readFiles[$file] = true;
		$free = self::freeClass($this->reflectionProvider);
		$frame = new Frame($free, $free, $name, $file, $key, $node, $caller, $call, $name . '()');
		if ($this->recorder !== null) {
			$this->recorder->entered($frame, null);
		}

		$flow = $this->leaving(
			$this->body($frame, $key, $vendor, $this->bound($frame, $caller, null, $states)),
			$frame,
			$caller,
			$call,
		);

		$out = self::returning($this->generated($flow, $node, $caller, $call), self::reasonFor($frame));
		if ($this->reflectionProvider->hasFunction(new FullyQualified($name), null)
			&& self::returnsNever($this->reflectionProvider->getFunction(new FullyQualified($name), null))) {
			$out = self::ended($out);
		}

		return $caller === null || $call === null ? $out : $this->unbound($out, $call, $node, $caller);
	}

	private static function returnsNever(FunctionReflection $function): bool
	{
		$returnType = $function->getVariants()[0]->getReturnType();

		return $returnType instanceof NeverType && $returnType->isExplicit();
	}

	/** A body's own returns run on in its caller; a break or continue cannot leave it. */
	private static function returning(Flow $flow, string $reason): Flow
	{
		$out = new Flow();
		foreach ($flow->buckets() as $bucket) {
			if (strncmp($bucket, self::BREAK_PREFIX, 6) === 0 || strncmp($bucket, self::CONTINUE_PREFIX, 9) === 0) {
				continue; // @codeCoverageIgnore malformed code: a break or continue past the body's loops is a compile error
			}

			$out->addAll($bucket === Flow::RETURN ? Flow::NEXT : $bucket, $flow->states($bucket), $reason);
		}

		return $out;
	}

	/**
	 * @param list<PathState> $states
	 */
	private function branch(Branch $node, Frame $frame, array $states): Flow
	{
		$reason = self::reasonFor($frame);
		$out = new Flow();
		$switch = $node->getKind() === Branch::KIND_SWITCH;
		$expression = $node->getKind() === Branch::KIND_EXPRESSION;

		$testing = $states;
		$carry = [];
		foreach ($node->getArms() as $index => $arm) {
			$entry = $carry;
			$carry = [];
			if ($arm->getTest() !== [] && $testing !== []) {
				$tested = $this->program($arm->getTest(), $frame, $testing);
				$out->absorbExits($tested, $reason);
				$testing = $tested->states(Flow::NEXT);
			}

			$untaken = [];
			$taken = [];
			$condition = $arm->getCondition();
			foreach ($testing as $state) {
				$holds = $condition === null
					? ($expression ? null : true)
					: $this->hooks->condition($condition, $frame, $state);
				if ($holds !== false) {
					$taken[] = $state;
				}

				if ($holds !== true) {
					$untaken[] = $state;
				}
			}

			if ($condition !== null) {
				$taken = $this->entering($condition, true, $frame, $taken);
				$untaken = $this->entering($condition, false, $frame, $untaken);
			}

			foreach ($arm->getAssumed() as [$assumed, $outcome]) {
				$taken = $this->entering($assumed, $outcome, $frame, $taken);
			}

			foreach ($taken as $state) {
				$entry[] = $state;
			}

			$testing = $untaken;
			if ($entry === []) {
				continue;
			}

			$flow = $this->recorder !== null
				? $this->recorded($node, $index, $frame, $entry, $arm->getBody())
				: $this->program($arm->getBody(), $frame, $entry);

			foreach ($flow->buckets() as $bucket) {
				$armStates = $flow->states($bucket);
				if ($bucket === Flow::NEXT && $arm->fallsThrough()) {
					$carry = $armStates;

					continue;
				}

				$out->addAll($switch ? self::leavingSwitch($bucket) : $bucket, $armStates, $reason);
			}
		}

		$out->addAll(Flow::NEXT, $carry, $reason);

		return $out;
	}

	/**
	 * The arm of a branch or the body of a loop run with the recorder told of each path entering and leaving it.
	 *
	 * @param list<PathState> $states
	 * @param list<Node> $program
	 */
	private function recorded(Node $node, ?int $arm, Frame $frame, array $states, array $program): Flow
	{
		$recorder = $this->recorder;
		assert($recorder !== null);
		$entering = [];
		foreach ($states as $state) {
			$entering[] = $recorder->block($node, $arm, true, $frame, $state);
		}

		return $this->program($program, $frame, $entering)
			->mapped(static fn (PathState $state): PathState => $recorder->block($node, $arm, false, $frame, $state));
	}

	private static function leavingSwitch(string $bucket): string
	{
		if ($bucket === self::BREAK_PREFIX . '1' || $bucket === self::CONTINUE_PREFIX . '1') {
			return Flow::NEXT;
		}

		return self::outerJump($bucket);
	}

	/**
	 * A loop: its body is entered on the paths its condition may hold on and skipped on those it may fail on; each run,
	 * ended or continued, runs the step, and the condition decides again (a do loop runs its body first).
	 *
	 * @param list<PathState> $states
	 */
	private function loop(Loop $node, Frame $frame, array $states): Flow
	{
		$unrolling = $node->getUnrolled();
		$variants = $unrolling === null ? null : $this->unrolledItems($unrolling, $frame);
		if ($unrolling !== null && $variants !== null) {
			return $this->unrolled($node, $unrolling, $variants, $frame, $states);
		}

		$reason = self::reasonFor($frame);
		$condition = $node->getCondition();
		$step = $node->getStep();
		$out = new Flow();
		$entry = $states;
		if (!$node->runsAtLeastOnce()) {
			[$entry, $skipping] = $this->decidedLoop($node, $frame, $states);
			$out->addAll(
				Flow::NEXT,
				$condition === null ? $skipping : $this->entering($condition, false, $frame, $skipping),
				$reason,
			);
		}

		$grew = false;
		do {
			$iterating = $this->iterating($node, $frame, $entry);
			if ($condition !== null && !$node->runsAtLeastOnce()) {
				$iterating = $this->entering($condition, true, $frame, $iterating);
			}

			$body = $this->recorder !== null
				? $this->recorded($node, null, $frame, $iterating, $node->getBody())
				: $this->program($node->getBody(), $frame, $iterating);
			$ran = $body->states(Flow::NEXT);
			foreach ($body->states(self::CONTINUE_PREFIX . '1') as $state) {
				$ran[] = $state;
			}

			$stepped = null;
			$leaving = $ran;
			$again = $ran;
			if ($step !== null) {
				$stepped = $this->program($step, $frame, $ran);
				[$again, $leaving] = $this->decidedLoop($node, $frame, $stepped->states(Flow::NEXT));
			}

			$entry = self::carried($again, $frame, $entry, $node->getAssigned(), $grew);
		} while ($grew);

		foreach ($body->buckets() as $bucket) {
			if ($bucket === Flow::NEXT || $bucket === self::CONTINUE_PREFIX . '1') {
				continue;
			}

			$out->addAll(
				$bucket === self::BREAK_PREFIX . '1' ? Flow::NEXT : self::outerJump($bucket),
				$body->states($bucket),
				$reason,
			);
		}

		if ($stepped !== null) {
			$out->absorbExits($stepped, $reason);
		}

		$out->addAll(
			Flow::NEXT,
			$condition === null ? $leaving : $this->entering($condition, false, $frame, $leaving),
			$reason,
		);

		return $out;
	}

	/**
	 * The paths a loop's condition may hold on and those it may fail on, as the hooks decide it (TraceHooks::condition());
	 * a foreach both, a for loop without a condition never fails.
	 *
	 * @param list<PathState> $states
	 * @return array{list<PathState>, list<PathState>}
	 */
	private function decidedLoop(Loop $node, Frame $frame, array $states): array
	{
		$condition = $node->getCondition();
		if ($condition === null) {
			return [$states, $node->getStep() === null ? $states : []];
		}

		$holding = [];
		$failing = [];
		foreach ($states as $state) {
			$holds = $this->hooks->condition($condition, $frame, $state);
			if ($holds !== false) {
				$holding[] = $state;
			}

			if ($holds !== true) {
				$failing[] = $state;
			}
		}

		return [$holding, $failing];
	}

	/**
	 * The arrays a foreach may iterate, item by item: the literal in its head or the hooks' answer.
	 *
	 * @return list<list<array{Int_|String_, Expr|null}>>|null null where the loop is not unrolled
	 */
	private function unrolledItems(Unrolling $unrolling, Frame $frame): ?array
	{
		$items = $unrolling->getItems();
		if ($items !== null) {
			return $this->writesLoopVariables($unrolling, $frame) ? null : [$items];
		}

		$known = $this->hooks->iteratedItems($unrolling->getIterated(), $frame);
		if ($known === null || $known === [] || count($known) > Unrolling::MAX_ITEMS) {
			return null;
		}

		$variants = [];
		foreach ($known as $variant) {
			$keyed = [];
			foreach ($variant as [$key, $value]) {
				if (!$key instanceof Int_ && !$key instanceof String_) {
					return null;
				}

				$keyed[] = [$key, $value];
			}

			$deduplicated = Unrolling::deduplicated($keyed);
			if ($deduplicated === null || count($deduplicated) > Unrolling::MAX_ITEMS) {
				return null;
			}

			$variants[] = $deduplicated;
		}

		return $this->writesLoopVariables($unrolling, $frame) ? null : $variants;
	}

	/**
	 * Whether the body of the loop may write a loop variable, an argument by the callee's declaration (the receiver of
	 * a method call `$this` or as the hooks type it).
	 */
	private function writesLoopVariables(Unrolling $unrolling, Frame $frame): bool
	{
		$effects = VariableEffects::of($frame->getNode());

		return Selection::writesAnyAsForeachUnrolling(
			$effects,
			$unrolling->getStatements(),
			$unrolling->getNames(),
			fn (CallLike $call, int $position): bool => $this->arguments->byReference(
				$call,
				$position,
				$effects,
				$frame->isFree() ? null : $frame->getLexicalClass(),
				fn (Expr $receiver): ?ClassReflection => $this->receiverClassOf($receiver, $frame),
				function (string $file): void {
					$this->readFiles[$file] = true;
				},
			),
		);
	}

	/**
	 * Runs the body once per item of each array, the loop's variables bound to the item's key and value.
	 *
	 * @param list<list<array{Int_|String_, Expr|null}>> $variants
	 * @param list<PathState> $states
	 */
	private function unrolled(Loop $node, Unrolling $unrolling, array $variants, Frame $frame, array $states): Flow
	{
		$keyName = $unrolling->getKey();
		$held = $unrolling->getItems() !== null && $unrolling->isPlain();
		$out = new Flow();
		foreach ($variants as $items) {
			$running = $states;
			foreach ($items as [$key, $value]) {
				$bindings = [];
				foreach ($unrolling->getValues() as [$name, $path]) {
					$bindings[$name] = Unrolling::element($value, $path);
				}

				if ($keyName !== null) {
					$bindings[$keyName] = $key;
				}

				$bound = $frame->withBoundLocals($bindings);
				if ($held && $value !== null) {
					$valueName = $unrolling->getValues()[0][0];
					$entering = [];
					foreach ($running as $state) {
						$state = $state->withLocal(
							$frame->activation(),
							$valueName,
							$this->held($value, $frame, $state),
						);
						$entering[] = $keyName === null ? $state : $state->withLocal(
							$frame->activation(),
							$keyName,
							[],
						);
					}
				} else {
					$entering = $this->iterating($node, $frame, $running);
				}

				$body = $this->program($node->getBody(), $bound, $entering);
				foreach ($body->buckets() as $bucket) {
					if ($bucket !== Flow::NEXT) {
						$out->addAll(self::outerJump($bucket), $body->states($bucket), self::reasonFor($frame));
					}
				}

				$running = $body->states(Flow::NEXT);
			}

			$out->addAll(Flow::NEXT, $running, self::reasonFor($frame));
		}

		return $out;
	}

	/**
	 * Each run of the body starts with the variables the loop assigns holding nothing traced, but a foreach value
	 * one of the objects the iterated property holds.
	 *
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	private function iterating(Loop $node, Frame $frame, array $states): array
	{
		if ($node->getAssigned() === []) {
			return $states;
		}

		$element = $node->getElement();
		$literal = $node->getLiteral();
		$iterating = [];
		foreach ($states as $state) {
			$elements = $element === null
				? []
				: ($element[1] instanceof PropertyFetch
					? Values::of($element[1], $frame, $state, $this->hooks)
					: $this->hooks->iterated($element[1], $frame, $state));
			$items = $literal === null ? [ValueId::UNKNOWN => true] : $this->held($literal, $frame, $state);
			foreach ($node->getAssigned() as $name) {
				$state = $state->withLocal($frame->activation(), $name, $items);
			}

			$iterating[] = $element === null
				? $state
				: $state->withLocal(
					$frame->activation(),
					$element[0],
					$elements === [] ? [ValueId::UNKNOWN => true] : $elements,
				);
		}

		return $iterating;
	}

	/**
	 * Runs the body again with what a run going on to the next one leaves in the locals added to their entry, until no
	 * local gains a value; the variables the loop assigns start each run anew.
	 *
	 * @param list<PathState> $again
	 * @param list<PathState> $entry
	 * @param list<string> $assigned
	 * @return list<PathState>
	 */
	private static function carried(array $again, Frame $frame, array $entry, array $assigned, bool &$grew): array
	{
		$activation = $frame->activation();
		$carried = [];
		$must = null;
		$heap = [];
		foreach ($again as $state) {
			$certain = [];
			foreach ($state->locals($activation) as $name => $ids) {
				if (strncmp($name, PathState::MUST, 6) === 0) {
					$certain[$name] = $ids;
				} else {
					$carried[$name] = ($carried[$name] ?? []) + $ids;
				}
			}

			$must = $must === null
				? $certain
				: PathState::unionLocals([$activation => $must], [$activation => $certain])[$activation] ?? [];

			foreach ($assigned as $name) {
				unset($carried[$name]);
			}

			$heap = PathState::unionLocals($heap, $state->getHeap());
		}

		$back = null;
		$recorded = null;
		foreach ($again as $state) {
			$back = $back === null ? $state->getDomain() : $back->joinedWith($state->getDomain(), '');
			$recording = $state->getRecording();
			if ($recording !== null) {
				$recorded = $recorded === null ? $recording : $recorded->joinedWith($recording, '');
			}
		}

		$grew = false;
		$widened = [];
		foreach ($entry as $state) {
			$domain = $state->getDomain();
			if ($back !== null && $domain instanceof ConvergingState && !$domain->covers($back)) {
				$state = $state->withDomain($domain->joinedWith($back, ''));
				$recording = $state->getRecording();
				if ($recording !== null && $recorded !== null) {
					$state = $state->withRecording($recording->joinedWith($recorded, ''));
				}

				$grew = true;
			}

			$grown = $state->withHeap(PathState::unionLocals($state->getHeap(), $heap));
			if ($grown !== $state && $grown->getHeap() !== $state->getHeap()) {
				$state = $grown;
				$grew = true;
			}

			foreach ($carried as $name => $ids) {
				$held = $state->local($activation, $name);
				$joined = $held + $ids;
				if (count($joined) !== count($held)) {
					$state = $state->withLocal($activation, $name, $joined);
					$grew = true;
				}
			}

			foreach ($state->locals($activation) as $name => $held) {
				if ($must === null || strncmp($name, PathState::MUST, 6) !== 0) {
					continue;
				}

				$kept = array_intersect_key($held, $must[$name] ?? []);
				if (count($kept) !== count($held)) {
					$state = $state->withLocal($activation, $name, $kept);
					$grew = true;
				}
			}

			$widened[] = $state;
		}

		return $widened;
	}

	private static function outerJump(string $bucket): string
	{
		foreach ([self::BREAK_PREFIX, self::CONTINUE_PREFIX] as $prefix) {
			if (strncmp($bucket, $prefix, strlen($prefix)) === 0) {
				return $prefix . (string) max(1, (int) substr($bucket, strlen($prefix)) - 1);
			}
		}

		return $bucket;
	}

	/**
	 * A try: a catch is entered from the paths leaving it by a throw the catch may take, of the code or of a position
	 * that may throw (throwingAt()); a finally block runs on every way out of the try and its catches but exit.
	 *
	 * @param list<PathState> $states
	 */
	private function tryNode(TryNode $node, Frame $frame, array $states): Flow
	{
		$reason = self::reasonFor($frame);
		$activation = $frame->activation();
		$outer = $this->catching[$activation] ?? 0;
		$catches = $node->getCatches();
		$finally = $node->getFinally();

		$this->catchingIn($activation, $outer + 1);
		try {
			$body = $this->program($node->getBody(), $frame, $states);
		} finally {
			$this->catchingIn($activation, $outer);
		}

		$out = new Flow();
		foreach ($body->buckets() as $bucket) {
			if ($bucket === Flow::THROW && $catches !== []) {
				continue;
			}

			$out->addAll($bucket, $body->states($bucket), $reason);
		}

		if ($catches !== []) {
			$types = $node->getTypes();
			$variables = $node->getVariables();
			$uncaught = $body->states(Flow::THROW);
			$this->catchingIn($activation, $outer + ($finally !== null ? 1 : 0));
			try {
				foreach ($catches as $index => $catch) {
					$caught = new Flow();
					$passing = [];
					foreach ($uncaught as $state) {
						$matches = $this->catches($types[$index] ?? [], $state->getVar(self::THROWN));
						if ($matches !== false) {
							$entering = $state->withoutVar(self::THROWN)->withoutVar(self::IMPLICIT);
							$variable = $variables[$index] ?? null;
							$caught->add(
								Flow::NEXT,
								$variable === null
									? $entering
									: $entering->withLocal($activation, $variable, [ValueId::UNKNOWN => true]),
								$reason,
							);
						}

						if ($matches !== true) {
							$passing[] = $state;
						}
					}

					$uncaught = $passing;
					$flow = $this->program($catch, $frame, $caught->states(Flow::NEXT));
					foreach ($flow->buckets() as $bucket) {
						$out->addAll($bucket, $flow->states($bucket), $reason);
					}
				}
			} finally {
				$this->catchingIn($activation, $outer);
			}

			$out->addAll(Flow::THROW, $uncaught, $reason);
		}

		$left = $finally === null ? $out : $this->finallyRun($finally, $out, $frame, $reason);
		if ($this->open > 0) {
			return $left;
		}

		$thrown = $left->states(Flow::THROW);
		$left->take(Flow::THROW);
		foreach ($thrown as $state) {
			if (!$state->hasVar(self::IMPLICIT)) {
				$left->add(Flow::THROW, $state, $reason);
			}
		}

		return $left;
	}

	private function catchingIn(string $activation, int $count): void
	{
		$this->open += $count - ($this->catching[$activation] ?? 0);
		$this->catching[$activation] = $count;
	}

	/**
	 * A path leaving by a throw runs the finally block without its class or mark and, running on, throws on with them.
	 *
	 * @param list<Node> $finally
	 */
	private function finallyRun(array $finally, Flow $out, Frame $frame, string $reason): Flow
	{
		$left = new Flow();
		foreach ($out->buckets() as $bucket) {
			if ($bucket === Flow::EXIT) {
				$left->addAll($bucket, $out->states($bucket), $reason);

				continue;
			}

			$pending = [];
			foreach ($out->states($bucket) as $state) {
				$thrown = $state->getVar(self::THROWN);
				$implicit = $state->hasVar(self::IMPLICIT);
				$key = ($thrown ?? '') . "\0" . ($implicit ? '1' : '');
				$pending[$key][0] = $thrown;
				$pending[$key][1] = $implicit;
				$pending[$key][2][] = $state->withoutVar(self::THROWN)->withoutVar(self::IMPLICIT);
			}

			foreach ($pending as [$thrown, $implicit, $entering]) {
				$after = $this->program($finally, $frame, $entering);
				foreach ($after->buckets() as $leaving) {
					foreach ($after->states($leaving) as $state) {
						if ($leaving !== Flow::NEXT) {
							$left->add($leaving, $state, $reason);
						} elseif ($implicit) {
							$left->add($bucket, $state->withVar(self::IMPLICIT, null), $reason);
						} else {
							$left->add(
								$bucket,
								$thrown === null ? $state : $state->withVar(self::THROWN, $thrown),
								$reason,
							);
						}
					}
				}
			}
		}

		return $left;
	}

	/**
	 * Whether a catch of the classes catches what a path throws, by PhpstanCatchResolver (a class thrown exactly, or with
	 * its subclasses).
	 *
	 * @param list<string> $types
	 * @return bool|null true when it provably does, false when it provably does not, null otherwise
	 */
	private function catches(array $types, ?string $thrown): ?bool
	{
		$class = null;
		if ($thrown !== null) {
			$class = substr($thrown, -1) === '+'
				? ThrownClass::orSubclass(substr($thrown, 0, -1))
				: ThrownClass::exactly($thrown);
		}

		$maybe = false;
		foreach ($types as $type) {
			$tier = $class !== null
				? $this->catchResolver->catches($class, $type)
				: (strtolower(ltrim($type, '\\')) === 'throwable' ? Tier::CERTAIN : Tier::POSSIBLE);
			if ($tier === Tier::CERTAIN) {
				return true;
			}

			$maybe = $maybe || $tier === Tier::POSSIBLE;
		}

		return $maybe ? null : false;
	}

	private static function jumpBucket(Jump $node): string
	{
		switch ($node->getKind()) {
			case Jump::RETURN:
				return Flow::RETURN;
			case Jump::THROW:
				return Flow::THROW;
			case Jump::EXIT:
				return Flow::EXIT;
			case Jump::BREAK:
				return self::BREAK_PREFIX . (string) $node->getLevels();
			default:
				return self::CONTINUE_PREFIX . (string) $node->getLevels();
		}
	}

	private static function reasonFor(Frame $frame): string
	{
		return 'conditionally in ' . $frame->label();
	}

	private function declaresNever(ReflectionMethod $target): bool
	{
		$declaringName = $target->getDeclaringClass()->getName();
		$key = self::methodKey($declaringName, $target->getName());
		if (isset($this->never[$key])) {
			return $this->never[$key];
		}

		if (!$this->reflectionProvider->hasClass($declaringName)) {
			return $this->never[$key] = false; // @codeCoverageIgnore PHPStan internals: unknown declaring class
		}

		$class = $this->reflectionProvider->getClass($declaringName);
		if (!$class->hasNativeMethod($target->getName())) {
			return $this->never[$key] = false;
		}

		$returnType = $class->getNativeMethod($target->getName())->getVariants()[0]->getReturnType();

		return $this->never[$key] = $returnType instanceof NeverType && $returnType->isExplicit();
	}

}
