<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use LogicException;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Variable;
use function array_keys;
use function implode;
use function ksort;
use function md5;
use function spl_object_id;
use function sprintf;

/**
 * The scope tier of a body's facts (the sketch's ScopeSink): what a PHPStan walk the consumer already runs knows and the
 * syntax cannot, fed per call (its callee resolved, whether it returns, which arguments it reads and writes) and per
 * condition (always true or false), kept with the body's facts and released with them. The answers depend only on what
 * was fed, never on the order: an answer fed twice joins with itself, and two answers that disagree join to POSSIBLE
 * with a reason. Feeding only refines what the syntax tier left POSSIBLE; a CERTAIN or NEVER syntax-tier effect stays.
 * Nothing fed: the answers are the syntax tier's. Anything stored from these answers keys on isScoped() and digest().
 * An answer is a function of what was fed when it is asked: a query made while the consumer's walk is still inside the
 * body sees the calls and conditions the walk has not reached yet at the syntax tier (sound: never more certain than
 * the truth, possibly less precise than after the walk). Feeding the whole body first and asking after the walk ended
 * (complete(), isComplete()) gives the body's full scope tier.
 */
final class ScopeFacts
{

	private VariableEffects $facts;

	/** @var array<int, array{CallLike, CallScope}> */
	private array $calls = [];

	/** @var array<int, array{Expr, int, int}> condition => it, its value by native types, by PHPDoc types (tiers) */
	private array $conditions = [];

	/** @var array<int, array{Node, int, int}> a loop's deciding node => it, whether its first iteration runs (tiers) */
	private array $loops = [];

	/** @var array<int, array<int, true>> call node => the positions of the arguments a walk wrote back */
	private array $writeBacks = [];

	/** @var array<int, CallLike> call node => the call, of the write-backs fed before their call */
	private array $writeBackNodes = [];

	/** @var array<int, Call>|null */
	private ?array $callsByNode = null;

	/** @var array<int, array{Call, int}>|null argument value node => its call and position */
	private ?array $argumentsByValue = null;

	private ?string $digest = null;

	private bool $complete = false;

	/** @var array<string, true> the contexts a whole walk completed the body in: '' a body's own, a class using a trait */
	private array $completed = [];

	/** @var array<string, true> */
	private array $dependencies = [];

	private bool $phpDocTypesAsCertain = false;

	private ?CatchResolver $catches = null;

	/** @var array{string, list<VariableEffect>}|null */
	private ?array $effects = null;

	/** @var array<int|string, array{string, ControlFlow}> by whether PHPDoc types are taken as certain (and the assumptions stating terminations) */
	private array $flows = [];

	/** @var array<int, array{Expr, CallEffect}> clone node => it, what its __clone() does */
	private array $clones = [];

	/** @var array<string, array{string, ObjectFacts}> by the assumptions and whether PHPDoc types are taken as certain */
	private array $objects = [];

	/** @var array<string, self> a trait method's scope tier per class using it, what that class's walks fed alone */
	private array $contexts = [];

	public function __construct(VariableEffects $facts)
	{
		$this->facts = $facts;
	}

	/** The call site of the body at the node, null when the node is none (or one of a function-like it declares). */
	public function callOf(Node $node): ?Call
	{
		if ($this->callsByNode === null) {
			$this->callsByNode = [];
			foreach ($this->facts->calls() as $call) {
				$this->callsByNode[spl_object_id($call->getNode())] = $call;
			}
		}

		$call = $this->callsByNode[spl_object_id($node)] ?? null;

		return $call !== null && $call->getNode() === $node ? $call : null;
	}

	public function feedCall(Call $call, CallScope $scope): void
	{
		if ($this->callOf($call->getNode()) !== $call) {
			throw new LogicException('The call is not of the body.');
		}

		$id = spl_object_id($call->getNode());
		$known = $this->calls[$id][1] ?? null;
		$joined = $known !== null ? $known->join($scope) : $scope;
		foreach ($this->writeBacks[$id] ?? [] as $position => $_) {
			$joined = $joined->withWrittenBack($position);
		}

		if ($joined !== $known) {
			$this->calls[$id] = [$call->getNode(), $joined];
			$this->digest = null;
		}
	}

	/**
	 * PHPStan's walk wrote the variable passed as an argument back after its call (WriteBackAdapter); a variable that is
	 * no argument of the body's calls (an assignment's, a foreach's) is not one and is ignored.
	 */
	public function feedWriteBack(Variable $value): void
	{
		if ($this->argumentsByValue === null) {
			$this->argumentsByValue = [];
			foreach ($this->facts->calls() as $call) {
				foreach ($call->getArguments() as $position => $arg) {
					$this->argumentsByValue[spl_object_id($arg->value)] = [$call, $position];
				}
			}
		}

		$argument = $this->argumentsByValue[spl_object_id($value)] ?? null;
		if ($argument === null || $argument[0]->getArguments()[$argument[1]]->value !== $value) {
			return;
		}

		[$call, $position] = $argument;
		$this->writtenBack($call->getNode(), $position);
	}

	/**
	 * Joins what was fed into another scope tier of these facts (a walk ScopePass staged and keeps) into this one, as if
	 * it had been fed here.
	 *
	 * @internal
	 */
	public function adopt(self $staged): void
	{
		if ($staged->facts !== $this->facts) {
			throw new LogicException('The scope tier is not of these facts.');
		}

		if ($staged->phpDocTypesAsCertain) {
			$this->phpDocTypesAsCertain = true;
		}

		$this->catches ??= $staged->catches;

		foreach ($staged->writeBacks as $id => $positions) {
			$node = $staged->calls[$id][0] ?? $staged->writeBackNodes[$id];
			foreach ($positions as $position => $_) {
				$this->writtenBack($node, $position);
			}
		}

		foreach ($staged->calls as [$node, $scope]) {
			$call = $this->callOf($node);
			if ($call !== null) {
				$this->feedCall($call, $scope);
			}
		}

		$this->conditions = self::joined($this->conditions, $staged->conditions, $changed);
		$this->loops = self::joined($this->loops, $staged->loops, $loopsChanged);
		if ($changed || $loopsChanged) {
			$this->digest = null;
		}

		foreach ($staged->clones as [$node, $effect]) {
			$this->feedClone($node, $effect);
		}
	}

	private function writtenBack(CallLike $node, int $position): void
	{
		$id = spl_object_id($node);
		if (isset($this->writeBacks[$id][$position])) {
			return;
		}

		$this->writeBacks[$id][$position] = true;
		$this->digest = null;
		if (isset($this->calls[$id])) {
			$this->calls[$id][1] = $this->calls[$id][1]->withWrittenBack($position);
		} else {
			$this->writeBackNodes[$id] = $node;
		}
	}

	/**
	 * Whether the node is a condition of the body whose outcome chooses a way: an if's, elseif's, while's, do-while's or
	 * for's (the last) condition, a ternary's, the left side of `&&`, `||`, `and`, `or` and `??`, a match arm's or switch
	 * case's condition.
	 */
	public function knowsCondition(Expr $condition): bool
	{
		return $this->facts->conditionOf($condition) !== null;
	}

	/**
	 * What a walk's scope says of a condition where it is evaluated: always true, always false, or either (null). With
	 * $native false the value holds by PHPDoc types only (the native types leave it open). A disagreement joins to
	 * either.
	 */
	public function feedCondition(Expr $condition, ?bool $value, bool $native = true): void
	{
		if (!$this->knowsCondition($condition)) {
			throw new LogicException('The condition is not of the body.');
		}

		$this->conditions = self::fed($this->conditions, $condition, $value, $native, $changed);
		if ($changed) {
			$this->digest = null;
		}
	}

	/**
	 * Whether the node decides whether a loop's first iteration runs: a while or for statement (its condition where the
	 * loop starts), a foreach's iterated expression (empty or not).
	 */
	public function knowsLoop(Node $loop): bool
	{
		return $this->facts->decidesLoop($loop);
	}

	/**
	 * What a walk's scope says of a loop's first iteration: it surely runs, it never does, or either (null); $native as
	 * for a condition.
	 */
	public function feedLoop(Node $loop, ?bool $runs, bool $native = true): void
	{
		if (!$this->knowsLoop($loop)) {
			throw new LogicException('The loop is not of the body.');
		}

		$this->loops = self::fed($this->loops, $loop, $runs, $native, $changed);
		if ($changed) {
			$this->digest = null;
		}
	}

	/**
	 * What a clone of the body (`clone $o`, PHP 8.5's `clone($o, [...])`) does: whether the cloned classes have a
	 * `__clone()` (CallEffect::cloned([]) when none has one); two feeds join.
	 */
	public function feedClone(Expr $clone, CallEffect $effect): void
	{
		$id = spl_object_id($clone);
		$known = $this->clones[$id] ?? null;
		$joined = $known !== null && $known[0] === $clone ? $known[1]->join($effect) : $effect;
		if ($known === null || $known[1] !== $joined) {
			$this->clones[$id] = [$clone, $joined];
			$this->digest = null;
		}
	}

	public function cloneAt(Expr $clone): ?CallEffect
	{
		$known = $this->clones[spl_object_id($clone)] ?? null;

		return $known !== null && $known[0] === $clone ? $known[1] : null;
	}

	/**
	 * The identity facts at the scope tier: over this tier's flow, with what was fed of each call (purity, fluent and
	 * copying results) and clone as the defaults, the assumptions' call effects first.
	 */
	public function objects(?Assumptions $assumptions = null, ?bool $phpDocTypesAsCertain = null): ObjectFacts
	{
		$phpDocTypesAsCertain ??= $this->phpDocTypesAsCertain;
		$digest = $this->digest();
		$key = ($assumptions !== null ? spl_object_id($assumptions) : 0) . ':' . (int) $phpDocTypesAsCertain;
		$known = $this->objects[$key] ?? null;
		if ($known !== null && $known[0] === $digest . ($assumptions !== null ? $assumptions->digest() : '')) {
			return $known[1];
		}

		$objects = ObjectFlow::build(
			$this->facts,
			$this->flow($phpDocTypesAsCertain, $assumptions),
			$this->effects(),
			$assumptions,
			$this,
		);
		$this->objects[$key] = [$digest . ($assumptions !== null ? $assumptions->digest() : ''), $objects];

		return $objects;
	}

	public function callAt(Node $call): ?CallScope
	{
		$known = $this->calls[spl_object_id($call)] ?? null;

		return $known !== null && $known[0] === $call ? $known[1] : null;
	}

	/**
	 * CERTAIN: always true, NEVER: always false, POSSIBLE: either (or the feeds disagreed), null: nothing fed; by native
	 * types, or with $phpDocTypesAsCertain by PHPDoc types too (PHPStan's treatPhpDocTypesAsCertain; null: the
	 * project's, as the feed was configured).
	 */
	public function conditionAt(Expr $condition, ?bool $phpDocTypesAsCertain = null): ?int
	{
		$phpDocTypesAsCertain ??= $this->phpDocTypesAsCertain;
		$known = $this->conditions[spl_object_id($condition)] ?? null;

		return $known !== null && $known[0] === $condition ? $known[$phpDocTypesAsCertain ? 2 : 1] : null;
	}

	/** CERTAIN: the loop's first iteration runs, NEVER: the loop never runs, POSSIBLE: either, null: nothing fed. */
	public function loopAt(Node $loop, ?bool $phpDocTypesAsCertain = null): ?int
	{
		$phpDocTypesAsCertain ??= $this->phpDocTypesAsCertain;
		$known = $this->loops[spl_object_id($loop)] ?? null;

		return $known !== null && $known[0] === $loop ? $known[$phpDocTypesAsCertain ? 2 : 1] : null;
	}

	/**
	 * The consumer's walk of the body ended: every call and condition it reaches was fed. ScopeFeed marks it at PHPStan's
	 * return statements node of a function, method, closure or property hook; a walk of a file's top level (or of an
	 * arrow function) says it here. It changes no answer, it says the answers are the walk's last.
	 * A trait method is walked once per class using it (PHPStan's context): each walk completes its context, and the
	 * facts hold the join of every context fed so far, whatever the order.
	 */
	public function complete(?string $context = null): void
	{
		$this->complete = true;
		$this->completed[$context ?? ''] = true;
	}

	/** Without a context: completed in any; with one: in that one ('' the body's own). */
	public function isComplete(?string $context = null): bool
	{
		return $context === null ? $this->complete : isset($this->completed[$context]);
	}

	/**
	 * The scope tier of one context once a walk completed the body in it: a trait method's as the class using it
	 * walked it, apart from the other classes' walks (this tier joins them all, in whatever order they came), the body's
	 * own ('') for any other body; null before.
	 */
	public function inContext(string $context): ?self
	{
		if ($context === '') {
			return isset($this->completed['']) ? $this : null;
		}

		$view = $this->contexts[$context] ?? null;

		return $view !== null && $view->isComplete($context) ? $view : null;
	}

	/**
	 * The tier a walk in a class using the trait feeds besides this one.
	 *
	 * @internal
	 */
	public function ofContext(string $context): self
	{
		return $context === '' ? $this : $this->contexts[$context] ??= new self($this->facts);
	}

	/**
	 * @return list<string>
	 */
	public function completedContexts(): array
	{
		return array_keys($this->completed);
	}

	/**
	 * The files the walks that completed the body depended on (ScopeWalk::walk()), besides the body's own.
	 *
	 * @return list<string>
	 */
	public function dependencies(): array
	{
		return array_keys($this->dependencies);
	}

	/**
	 * @param list<string> $files
	 *
	 * @internal
	 */
	public function dependOn(array $files): void
	{
		foreach ($files as $file) {
			$this->dependencies[$file] = true;
		}
	}

	/**
	 * The project's treatPhpDocTypesAsCertain, what flow(), objects(), conditionAt() and loopAt() follow without the
	 * flag: set by the feed (false until a feed configured with it feeds the body).
	 *
	 * @internal
	 */
	public function followPhpDocTypes(bool $certain): void
	{
		$this->phpDocTypesAsCertain = $certain;
	}

	/**
	 * @internal
	 */
	public function resolveCatchesWith(CatchResolver $catches): void
	{
		$this->catches = $catches;
	}

	public function treatsPhpDocTypesAsCertain(): bool
	{
		return $this->phpDocTypesAsCertain;
	}

	public function isScoped(): bool
	{
		return $this->calls !== []
			|| $this->conditions !== []
			|| $this->loops !== []
			|| $this->writeBacks !== []
			|| $this->clones !== [];
	}

	/** What was fed, by the nodes' positions in their file: part of every key of what is stored from these answers. */
	public function digest(): string
	{
		if ($this->digest !== null) {
			return $this->digest;
		}

		$parts = [];
		foreach ($this->calls as [$node, $scope]) {
			$parts[self::position($node)] = 'call ' . $scope->key();
		}

		foreach ($this->writeBackNodes as $id => $node) {
			if (!isset($this->calls[$id])) {
				$parts[self::position($node) . ':writeBack'] = 'writeBack ' . implode(
					',',
					array_keys($this->writeBacks[$id]),
				);
			}
		}

		foreach ($this->conditions as [$node, $native, $phpDoc]) {
			$parts[self::position($node) . ':condition'] = 'condition ' . $native . $phpDoc;
		}

		foreach ($this->loops as [$node, $native, $phpDoc]) {
			$parts[self::position($node) . ':loop'] = 'loop ' . $native . $phpDoc;
		}

		foreach ($this->clones as [$node, $effect]) {
			$parts[self::position($node) . ':clone'] = 'clone ' . $effect->key();
		}

		ksort($parts);
		$text = '';
		foreach ($parts as $position => $part) {
			$text .= $position . ' ' . $part . "\n";
		}

		return $this->digest = md5($text);
	}

	/**
	 * The body's effects as the scope tier knows them, in the same order: a by-reference argument's read and write
	 * resolved where a call was fed (a promised write is a WRITE, a by-value parameter writes NEVER and reads
	 * CERTAIN, a by-reference one does not read).
	 *
	 * @return list<VariableEffect>
	 */
	public function effects(): array
	{
		$digest = $this->digest();
		if ($this->effects !== null && $this->effects[0] === $digest) {
			return $this->effects[1];
		}

		$effects = $this->facts->effects();
		foreach ($this->facts->argumentEffects() as $index => [$call, $position]) {
			$effect = $effects[$index];
			$argument = $this->callAt($call) !== null ? $this->callAt($call)->getArgument($position) : null;
			if ($argument === null || $effect->getTier() !== Tier::POSSIBLE) {
				continue;
			}

			if ($effect->getKind() === VariableEffect::READ) {
				$effects[$index] = $effect->withScope(VariableEffect::READ, $argument->getRead());
			} elseif ($effect->getKind() === VariableEffect::MAY_WRITE && $argument->getWrite() === Tier::CERTAIN) {
				$effects[$index] = $effect->withScope(VariableEffect::WRITE, Tier::CERTAIN);
			} else {
				$effects[$index] = $effect->withScope($effect->getKind(), $argument->getWrite());
			}
		}

		/** @var list<VariableEffect> $scoped */
		$scoped = $effects;
		$this->effects = [$digest, $scoped];

		return $scoped;
	}

	/**
	 * The order the body runs its effects in at the scope tier: the scoped effects; a call that never returns ends its
	 * path (a stopping point of its own) by an exit (no catch, no finally block) or a throw of any class (to the catches
	 * around it, a catch of Throwable ending the throw's way) unless the assumptions state it; a condition's outcome it never has takes no way (its arm is dead: the writes
	 * in it reach nothing, the writes it would have replaced still reach); a loop whose first iteration surely runs has
	 * no zero-iteration path, one that never runs no way into its body. By native types; with $phpDocTypesAsCertain by
	 * PHPDoc types too, as PHPStan's own flow with treatPhpDocTypesAsCertain (a decision only PHPDoc types make is not
	 * certain: without the flag its arm may run). With assumptions, an operation they state as terminating ends its path
	 * (VariableEffects::flow()); the catches an operation stated with CallEffect::throwing() reaches are decided by
	 * PHPStan's classes when a feed fed the facts, unless the assumptions give their own (Assumptions::withCatches()).
	 */
	public function flow(?bool $phpDocTypesAsCertain = null, ?Assumptions $assumptions = null): ControlFlow
	{
		$phpDocTypesAsCertain ??= $this->phpDocTypesAsCertain;
		$terminations = $assumptions !== null ? $this->facts->terminations($assumptions, $this->catches) : [];
		$digest = $this->digest() . ($terminations !== [] ? ':' . $assumptions->digest() : '');
		$key = (int) $phpDocTypesAsCertain . ($terminations !== [] ? ':' . spl_object_id($assumptions) : '');
		$known = $this->flows[$key] ?? null;
		if ($known !== null && $known[0] === $digest) {
			return $known[1];
		}

		$stated = [];
		foreach ($terminations as [$operation]) {
			$stated[spl_object_id($operation)] = true;
		}

		foreach ($this->calls as [$node, $scope]) {
			if ($scope->neverReturns() && !isset($stated[spl_object_id($node)])) {
				$terminations[] = $this->facts->neverReturning($node);
			}
		}

		$defining = [];
		$effects = $this->effects();
		foreach ($this->facts->argumentEffects() as $index => [$call, $position]) {
			$argument = $this->callAt($call) !== null ? $this->callAt($call)->getArgument($position) : null;
			if (
				$argument !== null
				&& $argument->isByReference()
				&& $effects[$index]->getKind() === VariableEffect::MAY_WRITE
				&& $effects[$index]->getName() !== null
			) {
				$defining[$index] = true;
			}
		}

		$conditions = [];
		foreach ($this->conditions as $id => $decided) {
			$conditions[$id] = $decided[$phpDocTypesAsCertain ? 2 : 1];
		}

		$loops = [];
		foreach ($this->loops as $id => $decided) {
			$loops[$id] = $decided[$phpDocTypesAsCertain ? 2 : 1];
		}

		$flow = $this->facts->scopedFlow(
			$effects,
			['defining' => $defining, 'conditions' => $conditions, 'loops' => $loops],
			$terminations,
		);
		$this->flows[$key] = [$digest, $flow];

		return $flow;
	}

	/**
	 * @template T of Node
	 * @param array<int, array{T, int, int}> $known
	 * @param T $node
	 * @param-out bool $changed
	 * @return array<int, array{T, int, int}>
	 */
	private static function fed(array $known, Node $node, ?bool $value, bool $native, ?bool &$changed): array
	{
		$tier = $value === null ? Tier::POSSIBLE : ($value ? Tier::CERTAIN : Tier::NEVER);
		$nativeTier = $native ? $tier : Tier::POSSIBLE;
		$id = spl_object_id($node);
		$before = $known[$id] ?? null;
		$joined = $before !== null
			? [$node, Tier::join($before[1], $nativeTier), Tier::join($before[2], $tier)]
			: [$node, $nativeTier, $tier];
		$changed = $joined !== $before;
		$known[$id] = $joined;

		return $known;
	}

	/**
	 * @template T of Node
	 * @param array<int, array{T, int, int}> $known
	 * @param array<int, array{T, int, int}> $fed
	 * @param-out bool $changed
	 * @return array<int, array{T, int, int}>
	 */
	private static function joined(array $known, array $fed, ?bool &$changed): array
	{
		$changed = false;
		foreach ($fed as $id => [$node, $native, $phpDoc]) {
			$before = $known[$id] ?? null;
			$joined = $before !== null
				? [$node, Tier::join($before[1], $native), Tier::join($before[2], $phpDoc)]
				: [$node, $native, $phpDoc];
			if ($joined !== $before) {
				$known[$id] = $joined;
				$changed = true;
			}
		}

		return $known;
	}

	private static function position(Node $node): string
	{
		return sprintf('%010d:%010d:%s', $node->getStartFilePos(), $node->getEndFilePos(), $node->getType());
	}

}
