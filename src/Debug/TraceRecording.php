<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Debug;

use OriPhpstan\Trace\Compose\BudgetListener;
use OriPhpstan\Trace\Compose\Frame;
use OriPhpstan\Trace\Compose\OpaqueCall;
use OriPhpstan\Trace\Compose\PathObserver;
use OriPhpstan\Trace\Compose\PathState;
use OriPhpstan\Trace\Compose\TraceHooks;
use OriPhpstan\Trace\Compose\TraceRecorder;
use OriPhpstan\Trace\Compose\ValueId;
use OriPhpstan\Trace\Compose\Values;
use OriPhpstan\Trace\Ir\Branch;
use OriPhpstan\Trace\Ir\CallSite;
use OriPhpstan\Trace\Ir\Leaf;
use OriPhpstan\Trace\Ir\Loop;
use OriPhpstan\Trace\Ir\Node;
use OriPhpstan\Trace\Summary\MethodSummaries;
use OriPhpstan\Trace\VendorBoundary;
use PhpParser\Node as AstNode;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Expression;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use ReflectionMethod;
use ReflectionNamedType;
use function array_diff_key;
use function array_keys;
use function array_slice;
use function assert;
use function basename;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_string;
use function preg_replace;
use function spl_object_id;
use function sprintf;
use function str_repeat;
use function strlen;
use function strncmp;
use function strpos;
use function strtolower;
use function substr;
use function trim;

/**
 * The trace a dumpTrace() call asks for: what happens on each path to the objects of the dumped expression's classes,
 * how each call resolved and where each object came from; a neutral domain of its own, or a TraceDomain's trace.
 *
 * @phpstan-type Event array{seq: int, where: string, text: string, ids: array<string, true>, frame: string, context: list<string>, call: CallLike|null, node: AstNode|null, at: string|null, refused: array{string, string}|null, opened: string|null}
 *
 * @internal
 */
final class TraceRecording implements TraceHooks, BudgetListener, TraceRecorder, PathObserver
{

	public const MAX_TEXT = 60;

	/** The debug functions of the orisai PHPStan packages live in their Testing namespaces. */
	private const DEBUG_FUNCTION_VENDOR = 'oriphpstan\\';

	private const REFUSED = "\0not followed";

	private ReflectionProvider $reflectionProvider;

	private VendorBoundary $boundary;

	private MethodSummaries $summaries;

	private ?CallLike $current = null;

	/** @var list<string> */
	private array $targets;

	private string $entryClass;

	private string $dumpFile;

	private int $dumpPosition;

	private ShortNamePrinter $printer;

	private int $calls = 0;

	private int $sequence = 0;

	/** @var array<string, Event> */
	private array $events = [];

	/** @var array<string, string> */
	private array $origins = [];

	/** @var array<string, true> */
	private array $ownIds = [];

	/** @var array<int, array<string, true>> */
	private array $resolutions = [];

	/** @var array<int, array<string, true>> */
	private array $refusals = [];

	/** @var array<int, ReflectionMethod> */
	private array $targetMethods = [];

	/** @var array<int, ReflectionMethod> */
	private array $ownTargets = [];

	/** @var array<int, true> */
	private array $entered = [];

	/** @var array<string, bool> */
	private array $isTarget = [];

	private ?string $spent = null;

	/** @var list<array{array<string, true>, TraceHistory, array<string, list<string>>}> */
	private array $dumps = [];

	/** The hooks whose values a recorded expression evaluates to. */
	private TraceHooks $values;

	private ?TraceDomain $domain = null;

	/**
	 * @param list<string> $targets
	 */
	public function __construct(
		ReflectionProvider $reflectionProvider,
		VendorBoundary $boundary,
		MethodSummaries $summaries,
		array $targets,
		string $entryClass,
		string $dumpFile,
		int $dumpPosition
	)
	{
		$this->reflectionProvider = $reflectionProvider;
		$this->boundary = $boundary;
		$this->summaries = $summaries;
		$this->targets = $targets;
		$this->entryClass = $entryClass;
		$this->dumpFile = $dumpFile;
		$this->dumpPosition = $dumpPosition;
		$this->printer = new ShortNamePrinter();
		$this->values = $this;
	}

	/** A domain's trace runs in place of the recording's own, the recording reading values with its hooks. */
	public function runBy(TraceDomain $domain, TraceHooks $hooks): void
	{
		$this->domain = $domain;
		$this->values = $hooks;
	}

	public function getDomain(): ?TraceDomain
	{
		return $this->domain;
	}

	/**
	 * The object a parameter of the dumped body binds, arriving from a caller the trace does not read.
	 *
	 * @return array<string, true>
	 */
	public function parameter(int $position, string $name, string $class, string $method): array
	{
		$id = ValueId::allocation($class, '(parameter)', $position);
		$this->origins[$id] = sprintf('arrived as parameter #%d $%s of %s', $position + 1, $name, $method);

		return [$id => true];
	}

	public function isTarget(string $class): bool
	{
		if (isset($this->isTarget[$class])) {
			return $this->isTarget[$class];
		}

		if (!$this->reflectionProvider->hasClass($class)) {
			return $this->isTarget[$class] = false; // @codeCoverageIgnore the core allocates only classes reflection has
		}

		$reflection = $this->reflectionProvider->getClass($class);
		foreach ($this->targets as $target) {
			if (
				$reflection->getName() === $target
				|| ($this->reflectionProvider->hasClass($target)
					&& $reflection->isSubclassOfClass($this->reflectionProvider->getClass($target)))
			) {
				return $this->isTarget[$class] = true;
			}
		}

		return $this->isTarget[$class] = false;
	}

	public function getCalls(): int
	{
		return $this->calls;
	}

	public function getSpent(): ?string
	{
		return $this->spent;
	}

	/**
	 * @return list<array{array<string, true>, TraceHistory, array<string, list<string>>}> the objects reaching the dump
	 *     on each path, what happened on it and why the domain's answer for each object is open there
	 */
	public function getDumps(): array
	{
		return $this->dumps;
	}

	/**
	 * @return array<string, Event>
	 */
	public function getEvents(): array
	{
		return $this->events;
	}

	public function originOf(string $id): ?string
	{
		if ($id === ValueId::ENTRY) {
			return 'the object the trace runs on ($this of ' . $this->entryClass . ')';
		}

		return $this->origins[$id] ?? null;
	}

	/**
	 * @return list<string>
	 */
	public function resolutionsOf(CallLike $call): array
	{
		$resolutions = [];
		$id = spl_object_id($call);
		foreach ($this->resolutions[$id] ?? [] as $resolution => $_) {
			$resolutions[] = $resolution === self::REFUSED
				? 'not followed (' . implode('; ', array_keys($this->refusals[$id])) . ')'
				: $resolution;
		}

		return $resolutions;
	}

	public function targetOf(CallLike $call): ?ReflectionMethod
	{
		$id = spl_object_id($call);

		return $this->targetMethods[$id] ?? $this->ownTargets[$id] ?? null;
	}

	public function where(string $file, int $line): string
	{
		return $file === $this->dumpFile ? 'line ' . $line : self::relative($this->dumpFile, $file) . ':' . $line;
	}

	public function printed(AstNode $node): string
	{
		$text = $node instanceof Expr ? $this->printer->prettyPrintExpr($node) : $this->printer->prettyPrint([$node]);
		$text = trim((string) preg_replace('~\s+~', ' ', $text));

		return strlen($text) > self::MAX_TEXT ? substr($text, 0, self::MAX_TEXT) . '…' : $text;
	}

	public function entered(Frame $frame, ?string $model): void
	{
		$this->calls++;
		$call = $frame->getCall();
		if ($call === null) {
			return;
		}

		$how = $model !== null
			? 'modelled by ' . basename($model) . ':'
			: ($this->boundary->isFirstParty($frame->getStandingFile()) ? 'entered' : 'vendor, followed');
		$this->resolutions[spl_object_id($call)][$how . ' ' . $frame->label()] = true;
		$this->entered[spl_object_id($call)] = true;
		if ($frame->isFree()) {
			return;
		}

		$native = $frame->getLexicalClass()->getNativeReflection();
		if ($native->hasMethod($frame->getMethodName())) {
			$this->targetMethods[spl_object_id($call)] ??= $native->getMethod($frame->getMethodName());
		}
	}

	public function recursionCut(string $callee, ?CallLike $call): void
	{
		$this->calls++;
		if ($call !== null) {
			$this->resolutions[spl_object_id(
				$call,
			)]['not entered again: ' . $callee . ' already runs on the path'] = true;
		}
	}

	public function block(Node $node, ?int $arm, bool $entering, Frame $frame, PathState $state): PathState
	{
		$this->calls++;
		if (!$this->boundary->isFirstParty($frame->getStandingFile())) {
			return $state;
		}

		$history = self::history($state);
		$label = $this->blockLabel($node, $arm, $frame);

		return $state->withRecording($entering ? $history->within($label) : $history->without($label));
	}

	public function reached($node, Frame $frame, PathState $state): void
	{
		$this->calls++;
		if (
			!$node instanceof FuncCall
			|| $node->getStartFilePos() !== $this->dumpPosition
			|| $frame->getFile() !== $this->dumpFile
			|| $node->isPartialFunctionApplication()
		) {
			return;
		}

		$this->dumps[] = [
			Values::of($node->getArgs()[0]->value, $frame, $state, $this->values),
			self::history($state),
			$this->domain === null ? [] : $this->domain->openReasons($state->getDomain()),
		];
	}

	public function left(Frame $frame, PathState $state, bool $returning): void
	{
		// Only the paths reaching the dump call are read.
	}

	public function budgetSpent(string $reason): void
	{
		$this->spent = $reason;
	}

	public function leaf(Stmt $stmt, Frame $frame, PathState $state): PathState
	{
		if (!$stmt instanceof Expression || !$stmt->expr instanceof Assign || !$this->firstParty($frame)) {
			return $state;
		}

		$assign = $stmt->expr;
		$target = $assign->var;
		if (
			!$target instanceof PropertyFetch
			&& !$target instanceof NullsafePropertyFetch
			&& !$target instanceof StaticPropertyFetch
			&& !$target instanceof ArrayDimFetch
		) {
			return $state;
		}

		$stored = $this->followed(Values::of($assign->expr, $frame, $state, $this->values), $state);
		if ($stored !== []) {
			return $this->event(
				'stored into `' . $this->printed($target) . '`',
				$stmt->getStartLine(),
				$stored,
				$frame,
				$state,
				null,
				$stmt,
			);
		}

		$root = $target;
		while (
			$root instanceof ArrayDimFetch
			|| $root instanceof PropertyFetch
			|| $root instanceof NullsafePropertyFetch
		) {
			$root = $root->var;
		}

		$written = $root instanceof Variable && $root->name !== 'this'
			? $this->followed(Values::of($root, $frame, $state, $this->values), $state)
			: [];

		return $written === []
			? $state
			: $this->event(
				'writes `' . $this->printed($target) . '`',
				$stmt->getStartLine(),
				$written,
				$frame,
				$state,
				null,
				$stmt,
			);
	}

	public function beforeCall(CallLike $call, Frame $frame, PathState $state): PathState
	{
		$this->current = $call;
		if (!$this->firstParty($frame) || self::isDebugFunction($call)) {
			return $state;
		}

		$on = $call instanceof MethodCall || $call instanceof NullsafeMethodCall
			? $this->followed(Values::of($call->var, $frame, $state, $this->values), $state, false)
			: ($call instanceof StaticCall && $call->class instanceof Name && !$frame->isFree()
				&& in_array($call->class->toLowerString(), ['self', 'static', 'parent'], true)
				? $this->followed(Values::thisOf($frame, $state), $state, false)
				: []);
		if ($on !== []) {
			if (
				($call instanceof MethodCall || $call instanceof NullsafeMethodCall)
				&& $call->name instanceof Identifier
				&& array_diff_key($on, $this->ownIds) === []
			) {
				$this->onOwnIds($call, $call->name->toString());
			}

			return $this->event($this->printed($call), $call->getStartLine(), $on, $frame, $state, $call, $call);
		}

		$handed = $this->followed($this->handedIds($call, $frame, $state), $state);

		return $handed === []
			? $state
			: $this->event(
				'handed to `' . $this->printed($call) . '`',
				$call->getStartLine(),
				$handed,
				$frame,
				$state,
				$call,
				$call,
			);
	}

	/**
	 * A call on objects the domain knows by its own ids is a call of the one dumped class declaring the method, the
	 * method the domain's answer leaves unresolved.
	 */
	private function onOwnIds(CallLike $call, string $name): void
	{
		$declaring = [];
		foreach ($this->targets as $target) {
			if ($this->reflectionProvider->hasClass($target)) {
				$native = $this->reflectionProvider->getClass($target)->getNativeReflection();
				if ($native->hasMethod($name)) {
					$method = $native->getMethod($name);
					$declaring[$method->getDeclaringClass()->getName() . '::' . $method->getName()] = $method;
				}
			}
		}

		if (count($declaring) === 1) {
			foreach ($declaring as $method) {
				$this->ownTargets[spl_object_id($call)] = $method;
			}
		}
	}

	public function handsOver(CallLike $call, Frame $frame, PathState $state): bool
	{
		return $this->followed($this->handedIds($call, $frame, $state), $state) !== [];
	}

	public function opaqueCall(OpaqueCall $call, Frame $frame, PathState $state): PathState
	{
		$reason = self::reason($call->getReason());
		$this->resolutions[spl_object_id($call->getCall())][self::REFUSED] = true;
		$this->refusals[spl_object_id($call->getCall())][$reason] = true;
		$ids = [];
		foreach ($call->getHanded() as $expr) {
			$ids += Values::of($expr, $frame, $state, $this->values);
		}

		$ids = $this->followed($ids, $state);
		if ($ids === []) {
			return $state;
		}

		[$site, $line] = $this->site($frame, $call->getCall());

		return $this->event(
			'handed to `' . ($call->getCallee() ?? $this->printed(
				$call->getCall(),
			)) . '`, not followed (' . $reason . ')',
			$line,
			$ids,
			$site,
			$state,
			null,
			$call->getCall(),
			true,
			['handed to `' . ($call->getCallee() ?? $this->printed($call->getCall())) . '`', $reason],
		);
	}

	public function exposed(array $ids, Stmt $stmt, Frame $frame, PathState $state): PathState
	{
		$ids = $this->followed($ids, $state);
		if ($ids === []) {
			return $state;
		}

		return $this->event(
			'exposed to code the trace does not read: `' . $this->printed($stmt) . '`',
			$stmt->getStartLine(),
			$ids,
			$frame,
			$state,
			null,
			$stmt,
			true,
		);
	}

	public function escaped(array $ids, Frame $frame, PathState $state): PathState
	{
		$ids = $this->followed($ids, $state);
		if ($ids === []) {
			return $state;
		}

		[$site, $line] = $this->site($frame, null);

		return $this->event(
			'left the trace\'s sight from ' . $frame->label() . ' (returned outside or handed to a modelled call)',
			$line,
			$ids,
			$site,
			$state,
			null,
			null,
			true,
		);
	}

	public function allocation(
		New_ $call,
		ClassReflection $class,
		string $id,
		Frame $frame,
		PathState $state
	): PathState
	{
		if (!$this->isTarget($class->getName())) {
			return $state;
		}

		$this->origins[$id] ??= 'created at ' . $this->where($frame->getFile(), $call->getStartLine()) . ' ('
			. $class->getName() . ')';

		return $state;
	}

	public function value(Expr $expr, Frame $frame, PathState $state, ?string $assignedTo): array
	{
		if (
			$expr instanceof PropertyFetch
			&& $expr->var instanceof Variable
			&& $expr->var->name === 'this'
			&& $expr->name instanceof Identifier
			&& !$frame->isFree()
		) {
			$name = $expr->name->toString();
			$class = $frame->getLexicalClass();
			if (!$class->hasNativeProperty($name)) {
				return [];
			}

			foreach ($class->getNativeProperty($name)->getReadableType()->getObjectClassNames() as $held) {
				$id = ValueId::allocation($held, '(property ' . $class->getName() . '::$' . $name . ')', 0);
				$this->origins[$id] ??= 'read from property ' . $class->getName() . '::$' . $name
					. ', what was stored there before is not traced';

				return [$id => true];
			}

			return [];
		}

		if (
			!$expr instanceof CallLike
			|| $expr instanceof New_
			|| isset($this->entered[spl_object_id($expr)])
			|| $state->local($frame->activation(), ValueId::result($expr)) !== []
		) {
			return [];
		}

		$returned = $this->returnedClass($expr, $frame, $state);
		if ($returned === null) {
			return [];
		}

		$id = ValueId::allocation(
			$returned,
			'(returned) ' . $frame->getFile() . ':' . $expr->getStartFilePos(),
			$expr->getEndFilePos(),
		);
		$this->origins[$id] ??= 'returned by `' . $this->printed($expr) . '` at '
			. $this->where($frame->getFile(), $expr->getStartLine()) . ', whose body the trace did not read';

		return [$id => true];
	}

	public function iterated(Expr $expr, Frame $frame, PathState $state): array
	{
		return [];
	}

	public function iteratedItems(Expr $expr, Frame $frame): ?array
	{
		return null;
	}

	public function holdsFields(string $id): bool
	{
		return false; // @codeCoverageIgnore the core asks it only for ids of a domain, the recording mints none
	}

	public function condition(Expr $condition, Frame $frame, PathState $state): ?bool
	{
		if (!$condition instanceof ConstFetch) {
			return null;
		}

		$name = $condition->name->toLowerString();

		return $name === 'true' ? true : ($name === 'false' ? false : null);
	}

	/**
	 * Whether the call is skipped: a vendor body no model replaces is not read. The call is the one the composer
	 * dispatches right after telling the hooks it reaches it (beforeCall()).
	 */
	public function skipsCall(ReflectionMethod $target, Frame $frame): bool
	{
		$file = $target->getFileName();
		if (
			$file === false
			|| $target->isInternal()
			|| $this->boundary->isFirstParty($file)
			|| $this->summaries->modelOf($target) !== null
		) {
			return false;
		}

		if ($this->current !== null) {
			$this->resolutions[spl_object_id($this->current)]['vendor, not read by the dump: '
				. $target->getDeclaringClass()->getName() . '::' . $target->getName() . '()'] = true;
			$this->targetMethods[spl_object_id($this->current)] ??= $target;
		}

		return true;
	}

	public function models(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
	{
		return false;
	}

	public function boundaryCall(ReflectionMethod $target, $call, Frame $frame, PathState $state): ?array
	{
		return null; // @codeCoverageIgnore the core asks it only of hooks that model calls
	}

	public function undeclaredCall(ClassReflection $receiver, $call, Frame $frame, PathState $state): ?array
	{
		return null;
	}

	public function terminates(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
	{
		return false;
	}

	public function mayTerminate(string $methodName): bool
	{
		return false;
	}

	public function callsBack(ReflectionMethod $target, $call, Frame $frame, PathState $state): array
	{
		return []; // @codeCoverageIgnore the core asks it only of hooks that model calls
	}

	public function receiverClass(Expr $receiver, Frame $frame): ?ClassReflection
	{
		$class = null;
		if (
			$receiver instanceof PropertyFetch
			&& $receiver->var instanceof Variable
			&& $receiver->var->name === 'this'
			&& $receiver->name instanceof Identifier
			&& !$frame->isFree()
			&& $frame->getLexicalClass()->hasNativeProperty($receiver->name->toString())
		) {
			$type = $frame->getLexicalClass()->getNativeProperty($receiver->name->toString())->getNativeType();
			foreach ($type->getObjectClassNames() as $name) {
				$class = $name;
			}
		} elseif ($receiver instanceof Variable && is_string($receiver->name)) {
			foreach ($frame->getNode()->params as $param) {
				if (
					$param->var instanceof Variable
					&& $param->var->name === $receiver->name
					&& $param->type instanceof Name
				) {
					$class = $param->type->toString();
				}
			}
		}

		return $class !== null && $this->reflectionProvider->hasClass($class)
			? $this->reflectionProvider->getClass($class)
			: null;
	}

	public function eventHandlers($call, ClassReflection $receiver, Frame $frame): ?array
	{
		return null;
	}

	public function magicAccessor(ClassReflection $class, string $property, bool $write): ?string
	{
		return null;
	}

	public function replaces(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
	{
		return false;
	}

	public function mayOverride(ReflectionMethod $target, ClassReflection $receiver, Frame $frame): bool
	{
		return false;
	}

	public function unreachable(array $stmts, Frame $frame, PathState $state): PathState
	{
		return $state;
	}

	/** The call the composer dispatches: the one beforeCall() was last told of. */
	public function getCurrent(): ?CallLike
	{
		return $this->current;
	}

	/** How the domain answered a call, and the method the call resolved to. */
	public function resolved(?CallLike $call, string $resolution, ?ReflectionMethod $target): void
	{
		if ($call !== null) {
			$this->resolutions[spl_object_id($call)][$resolution] = true;
		}

		if ($call !== null && $target !== null) {
			$this->targetMethods[spl_object_id($call)] ??= $target;
		}
	}

	/**
	 * Objects the domain's value() named for an expression: ids of the domain's own are followed where the core knows no
	 * object of the dumped classes beside them.
	 *
	 * @param array<string, true> $ids
	 */
	public function named(Expr $expr, Frame $frame, array $ids): void
	{
		if ($this->followed($ids, new PathState([], new NeutralState()), false) === []) {
			foreach ($ids as $id => $_) {
				if (!ValueId::isCore($id)) {
					$this->ownIds[$id] = true;
				}
			}
		}

		foreach ($ids as $id => $_) {
			if (!isset($this->origins[$id]) && $this->isFollowed($id)) {
				$this->origins[$id] = 'named by the domain for `' . $this->printed($expr) . '` at '
					. $this->where($frame->getFile(), $expr->getStartLine());
			}
		}
	}

	/** Objects a call the domain answered returns on the path. */
	public function answered(CallLike $call, Frame $frame, PathState $state): void
	{
		$this->calls++;
		foreach ($state->local($frame->activation(), ValueId::result($call)) as $id => $_) {
			if (!isset($this->origins[$id]) && $this->isFollowed($id)) {
				$this->origins[$id] = 'returned by `' . $this->printed($call) . '` at '
					. $this->where($frame->getFile(), $call->getStartLine()) . ', as the domain answers it';
			}
		}
	}

	/** The domain's answer for an object opened at a statement or call, for the reason. */
	public function opened(string $id, string $reason, Frame $frame, ?AstNode $node, PathState $state): PathState
	{
		if (!$this->isFollowed($id)) {
			return $state;
		}

		[$site, $line] = $this->site($frame, $node instanceof CallLike ? $node : null);

		return $this->event(
			'opens the answer: ' . $reason,
			$node !== null && $site === $frame ? $node->getStartLine() : $line,
			[$id => true],
			$site,
			$state,
			null,
			$site === $frame ? $node : null,
			true,
			null,
			$reason,
		);
	}

	/**
	 * @param array<string, true> $ids
	 * @param array{string, string}|null $refused what a call refused was handed, and why it was refused
	 * @param string|null $opened why the domain's answer opened
	 */
	private function event(
		string $text,
		int $line,
		array $ids,
		Frame $frame,
		PathState $state,
		?CallLike $call,
		?AstNode $node,
		bool $loss = false,
		?array $refused = null,
		?string $opened = null
	): PathState
	{
		$history = self::history($state);
		$at = $loss && $node !== null && ($refused !== null || $opened !== null)
			? "at\0" . $frame->getFile() . ':' . $node->getStartFilePos() . '-' . $node->getEndFilePos()
			: null;
		$key = ($loss ? 'loss' : 'event') . "\0" . $frame->getFile() . ':'
			. ($node === null ? $frame->getKey() : $node->getStartFilePos() . '-' . $node->getEndFilePos())
			. "\0" . $text . "\0"
			. $history->contextKey();
		if (isset($this->events[$key])) {
			$this->events[$key]['ids'] += $ids;
		} else {
			$this->events[$key] = [
				'seq' => $this->sequence++,
				'where' => $this->where($frame->getFile(), $line),
				'text' => $text,
				'ids' => $ids,
				'frame' => $frame->getFile() === $this->dumpFile && $frame->getCaller() === null
					&& !$frame->getNode() instanceof Expr
					? ''
					: $frame->label(),
				'context' => $history->getContext(),
				'call' => $call,
				'node' => $node,
				'at' => $at,
				'refused' => $refused,
				'opened' => $opened,
			];
		}

		return $state->withRecording($at === null ? $history->with($key) : $history->with($key)->with($at));
	}

	/**
	 * The first-party frame a call made in vendor code was reached through, and the line of the call there.
	 *
	 * @return array{Frame, int}
	 */
	private function site(Frame $frame, ?CallLike $call): array
	{
		$line = $call === null ? $frame->getNode()->getStartLine() : $call->getStartLine();
		while (!$this->firstParty($frame)) {
			$caller = $frame->getCaller();
			$entering = $frame->getCall();
			if ($caller === null || $entering === null) {
				break; // @codeCoverageIgnore a trace enters at a first-party body
			}

			$line = $entering->getStartLine();
			$frame = $caller;
		}

		return [$frame, $line];
	}

	private function firstParty(Frame $frame): bool
	{
		return $this->boundary->isFirstParty($frame->getStandingFile());
	}

	/**
	 * @param array<string, true> $ids
	 * @return array<string, true>
	 */
	private function followed(array $ids, PathState $state, bool $reaching = true): array
	{
		$followed = [];
		foreach ($reaching ? Values::reachable($ids, $state) : $ids as $id => $_) {
			if ($this->isFollowed($id)) {
				$followed[$id] = true;
			}
		}

		return $followed;
	}

	private function isFollowed(string $id): bool
	{
		if ($id === ValueId::ENTRY) {
			return $this->isTarget($this->entryClass);
		}

		return isset($this->ownIds[$id])
			|| (ValueId::isAllocation($id) && $this->isTarget(ValueId::allocatedClass($id)));
	}

	/**
	 * @return array<string, true>
	 */
	private function handedIds(CallLike $call, Frame $frame, PathState $state): array
	{
		$ids = [];
		if ($call instanceof MethodCall || $call instanceof NullsafeMethodCall) {
			$ids += Values::of($call->var, $frame, $state, $this->values);
		} elseif ($call instanceof StaticCall && $call->class instanceof Name && !$frame->isFree()) {
			$ids += Values::thisOf($frame, $state);
		}

		if ($call->isPartialFunctionApplication() || self::isDebugFunction($call)) {
			return $ids; // @codeCoverageIgnore the composer asks no hook of a first-class callable or an analysis-only call
		}

		foreach ($call->getArgs() as $arg) {
			$ids += Values::of($arg->value, $frame, $state, $this->values);
		}

		return $ids;
	}

	private function returnedClass(CallLike $call, Frame $frame, PathState $state): ?string
	{
		$receiver = null;
		if ($call instanceof MethodCall || $call instanceof NullsafeMethodCall) {
			foreach (Values::of($call->var, $frame, $state, $this->values) as $id => $_) {
				$receiver = $id === ValueId::ENTRY
					? $this->entryClass
					: (ValueId::isAllocation($id) ? ValueId::allocatedClass($id) : null);
				if ($receiver !== null) {
					break;
				}
			}

			if (
				$receiver === null
				&& $call->var instanceof Variable
				&& $call->var->name === 'this'
				&& !$frame->isFree()
			) {
				$receiver = $frame->getLexicalClass()->getName();
			}
		} elseif ($call instanceof StaticCall && $call->class instanceof Name) {
			$lower = $call->class->toLowerString();
			$receiver = in_array($lower, ['self', 'static'], true)
				? ($frame->isFree() ? null : $frame->getLexicalClass()->getName())
				: $call->class->toString();
		} elseif ($call instanceof FuncCall && $call->name instanceof Name) {
			if (!$this->reflectionProvider->hasFunction($call->name, null)) {
				return null;
			}

			foreach ($this->reflectionProvider->getFunction($call->name, null)->getVariants()[0]->getReturnType()
				->getObjectClassNames() as $class) {
				return $class;
			}

			return null;
		}

		if (
			$receiver === null
			|| !($call->name ?? null) instanceof Identifier
			|| !$this->reflectionProvider->hasClass($receiver)
		) {
			return null;
		}

		$native = $this->reflectionProvider->getClass($receiver)->getNativeReflection();
		$name = $call->name->toString();
		if (!$native->hasMethod($name)) {
			return null;
		}

		$type = $native->getMethod($name)->getReturnType();
		if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
			return null;
		}

		return in_array(strtolower($type->getName()), ['self', 'static'], true) ? $receiver : $type->getName();
	}

	private function blockLabel(Node $node, ?int $arm, Frame $frame): string
	{
		$file = $frame->getFile();
		if ($node instanceof Loop || !$node instanceof Branch || $arm === null) {
			return 'in a loop (body at ' . $this->where(
				$file,
				$node instanceof Loop ? self::firstLine($node->getBody()) : 0,
			) . ')';
		}

		$arms = $node->getArms();
		$condition = $arms[$arm]->getCondition();
		if ($condition !== null && $node->getKind() !== Branch::KIND_EXPRESSION) {
			return 'when `' . $this->printed($condition) . '`';
		}

		if ($node->getKind() === Branch::KIND_EXPRESSION) {
			$line = self::firstLine($arms[0]->getBody());

			return $arm === 0 ? 'when the operand at ' . $this->where($file, $line) . ' runs' : 'when it does not';
		}

		$previous = [];
		foreach (array_slice($arms, 0, $arm) as $before) {
			$tested = $before->getCondition();
			if ($tested !== null) {
				$previous[] = '`' . $this->printed($tested) . '`';
			}
		}

		if ($previous === []) {
			return 'in the default arm';
		}

		return count($previous) === 1 ? 'when not ' . $previous[0] : 'when none of ' . implode(', ', $previous);
	}

	/**
	 * @param list<Node> $program
	 */
	private static function firstLine(array $program): int
	{
		foreach ($program as $node) {
			if ($node instanceof Leaf) {
				return $node->getStmt()->getStartLine();
			}

			if ($node instanceof CallSite) {
				return $node->getCall()->getStartLine();
			}

			if ($node instanceof Loop) {
				// @codeCoverageIgnoreStart a loop's body and an operand start with a statement or a call
				$line = self::firstLine($node->getBody());
				if ($line !== 0) {
					return $line;
				}

				// @codeCoverageIgnoreEnd
			}

			if ($node instanceof Branch) {
				// @codeCoverageIgnoreStart a loop's body and an operand start with a statement or a call
				foreach ($node->getArms() as $arm) {
					$condition = $arm->getCondition();
					$line = $condition === null ? self::firstLine($arm->getBody()) : $condition->getStartLine();
					if ($line !== 0) {
						return $line;
					}
				}

				// @codeCoverageIgnoreEnd
			}
		}

		return 0;
	}

	private static function isDebugFunction(CallLike $call): bool
	{
		if (!$call instanceof FuncCall || !$call->name instanceof Name) {
			return false;
		}

		$name = strtolower($call->name->toString());

		return strncmp($name, self::DEBUG_FUNCTION_VENDOR, strlen(self::DEBUG_FUNCTION_VENDOR)) === 0
			&& strpos($name, '\\testing\\') !== false;
	}

	private static function reason(string $reason): string
	{
		switch ($reason) {
			case OpaqueCall::UNRESOLVED:
				return 'the callee is not resolved: no such method or function, a dynamic name or a receiver of unknown class';
			case OpaqueCall::UNREADABLE:
				return 'its body cannot be read';
			case OpaqueCall::LIMIT:
				return 'the depth or the budget of the trace is spent';
			case OpaqueCall::UNBOUND:
				return 'an argument is not bound to a parameter the body traces';
			case OpaqueCall::OVERRIDABLE:
				return 'an override the trace does not read may run';
			default:
				return 'its body runs later, if at all';
		}
	}

	private static function history(PathState $state): TraceHistory
	{
		$history = $state->getRecording();
		assert($history instanceof TraceHistory);

		return $history;
	}

	private static function relative(string $from, string $to): string
	{
		$base = explode('/', (string) preg_replace('~/[^/]*$~', '', $from));
		$parts = explode('/', $to);
		$common = 0;
		while (isset($base[$common], $parts[$common]) && $base[$common] === $parts[$common]) {
			$common++;
		}

		$up = count($base) - $common;

		return str_repeat('../', $up) . implode('/', array_slice($parts, $common));
	}

}
