<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use LogicException;
use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use function array_key_first;
use function array_keys;
use function array_pop;
use function count;
use function intdiv;
use function ksort;
use function spl_object_id;

// The order a body runs its effects in, at the syntax tier: blocks of effects run in order with the blocks that may
// follow each. Conditions are not evaluated (each branch may run), a loop's condition runs before every iteration and
// its body may run again, a try's every position may continue in its catches (and its finally), a never-returning call
// is not known. A position is before or after a node: a variable read directly as an operand is read when the
// operation runs (`$a + ($a = 1)` reads the written `$a`). Answered from the structure built with the effects, without
// walking the syntax again; each variable's reaching writes are computed once.
final class ControlFlow
{

	public const ENTRY = 0;

	public const EXIT = 1;

	public const IMPLICIT_EXIT = 2;

	public const BLOCK = 1_048_576;

	// A block's step below -1 is an operation (a call, an include, an eval) without an effect of its own: OPERATION
	// for the first of the body, one less for each next.
	public const OPERATION = -2;

	// A reaching write's key for a write through that defined the variable: the effect's index and this.
	private const DEFINED = 1 << 40;

	private const REBINDING = [
		VariableEffect::WRITE => true,
		VariableEffect::UPDATE => true,
		VariableEffect::UNSET => true,
		VariableEffect::BIND => true,
	];

	private Node $node;

	/** @var list<VariableEffect> */
	private array $effects;

	/** @var list<list<int>> */
	private array $blocks;

	/** @var list<list<int>> */
	private array $successors;

	/** @var array<int, int> */
	private array $throws;

	/** @var array<int, int> */
	private array $entries;

	/** @var array<int, int> */
	private array $exits;

	/** @var array<int, list<int>> */
	private array $happens;

	/** @var array<int, true> */
	private array $definite;

	/** @var list<array{string, Node, int, int}> */
	private array $stops;

	private bool $open;

	/** @var list<Node> */
	private array $operations;

	/** @var list<int> how many effects of the body precede each operation */
	private array $operationOrder;

	/** @var array<int, int>|null */
	private ?array $operationIndexes = null;

	/** @var array<string, array<int, array<int, true>>> */
	private array $reaching = [];

	/** @var array<int, Assumptions> the assumptions asked with, validated and kept so their ids stay theirs */
	private array $assumed = [];

	/** @var array<int, int> block => the offset of the first call in it that never returns */
	private array $ends = [];

	/** @var list<Node> */
	private array $neverCalls;

	/** @var array<int, true> may-writes of by-reference arguments, which define the variable */
	private array $defining = [];

	/** @var array<int, true>|null the blocks only a call that never returns leads to */
	private ?array $cutOff = null;

	/** @var array<string, true>|null */
	private ?array $aliased = null;

	/** @var array<int, int>|null */
	private ?array $indexes = null;

	private static int $reachingComputed = 0;

	/**
	 * @param list<VariableEffect> $effects
	 * @param array{
	 *     blocks: list<list<int>>,
	 *     successors: list<list<int>>,
	 *     throws: array<int, int>,
	 *     entries: array<int, int>,
	 *     exits: array<int, int>,
	 *     happens: array<int, list<int>>,
	 *     definite: array<int, true>,
	 *     stops: list<array{string, Node, int, int}>,
	 *     operations: list<Node>,
	 *     operationOrder: list<int>,
	 *     arguments: array<int, array{CallLike, int}>,
	 *     open: bool
	 * } $flow
	 * @param list<Node> $neverCalls the calls, of the operations, the scope says never return
	 * @param array{defining?: array<int, true>} $scope what the scope tier decided besides the effects
	 */
	public function __construct(Node $node, array $effects, array $flow, array $neverCalls = [], array $scope = [])
	{
		$this->defining = $scope['defining'] ?? [];
		$this->node = $node;
		$this->effects = $effects;
		$this->blocks = $flow['blocks'];
		$this->successors = $flow['successors'];
		$this->throws = $flow['throws'];
		$this->entries = $flow['entries'];
		$this->exits = $flow['exits'];
		$this->happens = $flow['happens'];
		$this->definite = $flow['definite'];
		$this->stops = $flow['stops'];
		$this->open = $flow['open'];
		$this->operations = $flow['operations'];
		$this->operationOrder = $flow['operationOrder'];
		$this->neverCalls = $neverCalls;
		foreach ($neverCalls as $call) {
			foreach ($this->operationPositions($call) as $position) {
				$block = intdiv($position, self::BLOCK);
				$offset = $position % self::BLOCK;
				if (!isset($this->ends[$block]) || $this->ends[$block] > $offset) {
					$this->ends[$block] = $offset;
				}
			}
		}
	}

	public static function reachingComputed(): int
	{
		return self::$reachingComputed;
	}

	// A body with `goto` is not followed: every answer is possible.
	public function isOpen(): bool
	{
		return $this->open;
	}

	// The writes of the variable that may be the last before the node runs (a variable read: before it is read). With
	// assumptions, an assumed operation writes as assumed instead of its own effects on the variable; with $throughs,
	// a write through an offset or property of a defined value (a modification: `$a[] = 1`) is listed too, after the
	// write it modifies, which still reaches.

	/**
	 * @param Node|Point $at
	 */
	public function reachingWrites(
		$at,
		string $name,
		?Assumptions $assumptions = null,
		bool $throughs = false
	): ReachingWrites
	{
		return $this->reachingAt([$this->before($at)], $name, $this->assumed($assumptions), $throughs);
	}

	// The writes of the variable that may be the last before the effect happens (of its own variable by default).
	public function reachingWritesBefore(
		VariableEffect $effect,
		?string $name = null,
		?Assumptions $assumptions = null,
		bool $throughs = false
	): ReachingWrites
	{
		$name ??= $effect->getName();
		if ($name === null) {
			throw new LogicException('An effect on no named variable needs the name asked about.');
		}

		return $this->reachingAt(
			$this->happens[$this->indexOf($effect)] ?? [],
			$name,
			$this->assumed($assumptions),
			$throughs,
		);
	}

	// The writes of the variable that may be the last when the body ends: at its end, a return, an exit, a throw no
	// catch of the body takes, a call that never returns (an exception a call throws past every catch is not an end).
	public function reachingWritesAtExit(
		string $name,
		?Assumptions $assumptions = null,
		bool $throughs = false
	): ReachingWrites
	{
		return $this->reachingAt([self::EXIT * self::BLOCK], $name, $this->assumed($assumptions), $throughs);
	}

	// The writes of the variable that may be the last where the stopping point (of this flow's stoppingPoints()) stops
	// the body: a return's after its value, a throw's after the thrown value, the end after the last statement.
	public function reachingWritesAtStop(
		StoppingPoint $stop,
		string $name,
		?Assumptions $assumptions = null,
		bool $throughs = false
	): ReachingWrites
	{
		if ($stop->getPositions() === []) {
			throw new LogicException('The stopping point is not of a flow.');
		}

		return $this->reachingAt($stop->getPositions(), $name, $this->assumed($assumptions), $throughs);
	}

	// Whether $to runs after $from has run: on every path from $from that ends the body normally or by return, throw
	// or exit (CERTAIN), on some (POSSIBLE) or on none (NEVER).

	/**
	 * @param Node|Point $from
	 * @param Node|Point $to
	 */
	public function reaches($from, $to): int
	{
		$after = $this->after($from);
		$before = $this->before($to);
		if (!$this->reach($after, $before)) {
			return Tier::NEVER;
		}

		if ($this->open) {
			return Tier::POSSIBLE;
		}

		return $this->reach($after, self::EXIT * self::BLOCK, $before) ? Tier::POSSIBLE : Tier::CERTAIN;
	}

	// Whether $earlier has run whenever $at runs: on every path from the body's entry to $at (CERTAIN), on some, on
	// none (or $at never runs: NEVER).

	/**
	 * @param Node|Point $earlier
	 * @param Node|Point $at
	 */
	public function ranBefore($earlier, $at): int
	{
		$after = $this->after($earlier);
		$before = $this->before($at);
		if (!$this->reach(0, $after) || !$this->reach($after, $before)) {
			return Tier::NEVER;
		}

		if ($this->open) {
			return Tier::POSSIBLE;
		}

		return $this->reach(0, $before, $after) ? Tier::POSSIBLE : Tier::CERTAIN;
	}

	// Whether the variable is written, updated, unset, bound or may be written (with $throughs also written through)
	// between $from having run and $to running: on every path (CERTAIN), on some, on none; an assumed operation changes
	// it as assumed.

	/**
	 * @param Node|Point $from
	 * @param Node|Point $to
	 */
	public function changedBetween(
		$from,
		$to,
		string $name,
		bool $throughs = false,
		?Assumptions $assumptions = null
	): int
	{
		$assumptions = $this->assumed($assumptions);
		$after = $this->after($from);
		$before = $this->before($to);
		if (!$this->reach($after, $before)) {
			return Tier::NEVER;
		}

		if ($this->open) {
			return Tier::POSSIBLE;
		}

		$cuts = [];
		$changed = false;
		$changes = [];
		foreach ($this->effects as $index => $effect) {
			if ($assumptions !== null && $this->replaced($effect, $name, $assumptions)) {
				continue;
			}

			$change = $this->change($index, $effect, $name, $throughs);
			if ($change !== Tier::NEVER) {
				$changes[] = [$change, $this->happens[$index] ?? []];
			}
		}

		if ($assumptions !== null) {
			foreach ($assumptions->operations() as $operation) {
				$tier = $assumptions->tierAt($operation, $name);
				if ($tier !== null && $tier !== Tier::NEVER) {
					$changes[] = [$tier, $this->operationPositions($operation)];
				}
			}
		}

		foreach ($changes as [$change, $positions]) {
			foreach ($positions as $position) {
				if ($change === Tier::CERTAIN) {
					$cuts[intdiv($position, self::BLOCK)][$position % self::BLOCK] = true;
				}

				$changed = $changed || ($this->reach($after, $position) && $this->reach($position + 1, $before));
			}
		}

		if (!$changed) {
			return isset($this->aliased()[$name]) ? Tier::POSSIBLE : Tier::NEVER;
		}

		return $this->reach($after, $before, null, $cuts) ? Tier::POSSIBLE : Tier::CERTAIN;
	}

	/**
	 * @return list<StoppingPoint>
	 */
	public function stoppingPoints(): array
	{
		$stops = $this->stops;
		foreach ($this->neverCalls as $call) {
			foreach ($this->operationPositions($call) as $position) {
				$stops[] = [StoppingPoint::NEVER_CALL, $call, Tier::NEVER, $position];
			}
		}

		$points = [];
		foreach ($stops as [$kind, $node, $caught, $position]) {
			if (!$this->reach(0, $position)) {
				$runs = Tier::NEVER;
			} elseif ($this->open || $this->reach(0, self::EXIT * self::BLOCK, $position)) {
				$runs = Tier::POSSIBLE;
			} else {
				$runs = Tier::CERTAIN;
			}

			$points[] = new StoppingPoint($kind, $node, $caught, $runs, [$position]);
		}

		return $points;
	}

	// Whether the body evaluates the node (its own, not one of a function-like it declares).
	public function knows(Node $node): bool
	{
		return $node === $this->node || isset($this->entries[spl_object_id($node)]);
	}

	/**
	 * @param Node|Point $at
	 */
	public function before($at): int
	{
		$node = $at instanceof Point ? $at->getNode() : $at;
		if ($node === $this->node) {
			return 0;
		}

		$position = $this->entries[spl_object_id($node)] ?? null;
		if ($position === null) {
			throw new LogicException('The node is not evaluated by the body.');
		}

		return $position;
	}

	/**
	 * @param Node|Point $at
	 */
	public function after($at): int
	{
		$node = $at instanceof Point ? $at->getNode() : $at;
		if ($node === $this->node) {
			return self::EXIT * self::BLOCK;
		}

		$position = $this->exits[spl_object_id($node)] ?? null;
		if ($position === null) {
			throw new LogicException('The node is not evaluated by the body.');
		}

		return $position;
	}

	/**
	 * @param list<int> $positions
	 */
	private function reachingAt(
		array $positions,
		string $name,
		?Assumptions $assumptions,
		bool $throughs
	): ReachingWrites
	{
		$partial = [];
		if ($this->open) {
			$partial[] = new Reason('goto');
		}

		if (isset($this->aliased()[$name])) {
			$partial[] = new Reason(Reason::REFERENCE);
		}

		$reaching = [];
		if ($this->open) {
			$reaching[-1] = true;
			foreach ($this->blocks as $steps) {
				foreach ($steps as $index) {
					$state = [];
					$this->apply($index, $name, $state, $assumptions, $throughs);
					$reaching += $state;
				}
			}
		} else {
			$in = $this->in($name, $assumptions, $throughs);
			foreach ($positions as $position) {
				$block = intdiv($position, self::BLOCK);
				if (!isset($in[$block]) || $position % self::BLOCK > ($this->ends[$block] ?? self::BLOCK)) {
					continue;
				}

				$state = $in[$block];
				for ($offset = 0; $offset < $position % self::BLOCK; $offset++) {
					$this->apply($this->blocks[$block][$offset], $name, $state, $assumptions, $throughs);
				}

				$reaching += $state;
			}
		}

		// A write through that defined the variable is a base write, one that modified a defined value is not; with
		// throughs, the only base write reaching is CERTAIN (on every path the value starts from it).
		$bases = [];
		$distinct = [];
		foreach (array_keys($reaching) as $index) {
			$effect = $index >= self::DEFINED ? $index - self::DEFINED : $index;
			$distinct[$effect] = true;
			if ($index >= self::DEFINED || $index < 0 || $this->effects[$index]->getKind() !== VariableEffect::WRITE_THROUGH) {
				$bases[$effect] = true;
			}
		}

		$tier = count($distinct) === 1 && $partial === [] ? Tier::CERTAIN : Tier::POSSIBLE;
		$base = null;
		if ($throughs && $tier === Tier::POSSIBLE && $partial === [] && count($bases) === 1) {
			$base = array_key_first($bases);
			if ($base === -1 || ($base >= 0 && $this->effects[$base]->getKind() === VariableEffect::UNSET)) {
				$base = null;
			}
		}

		$ordered = [];
		foreach (array_keys($distinct) as $index) {
			if ($index >= 0) {
				$ordered[2 * $index + 1] = new ReachingWrite(
					$this->effects[$index],
					$index === $base ? Tier::CERTAIN : $tier,
				);
			} elseif ($index === -1) {
				$ordered[-1] = new ReachingWrite(null, $tier);
			} else {
				$operation = self::OPERATION - $index;
				$ordered[2 * $this->operationOrder[$operation]] = new ReachingWrite(
					null,
					$index === $base ? Tier::CERTAIN : $tier,
					$this->operations[$operation],
				);
			}
		}

		ksort($ordered);
		$writes = [];
		foreach ($ordered as $write) {
			$writes[] = $write;
		}

		return new ReachingWrites($writes, $partial);
	}

	/**
	 * @return array<int, array<int, true>> the writes reaching each block's start, of the blocks the entry reaches
	 */
	private function in(string $name, ?Assumptions $assumptions, bool $throughs): array
	{
		$key = $name . ($throughs ? "\0through" : '') . ($assumptions !== null ? "\0" . spl_object_id(
			$assumptions,
		) : '');
		if (isset($this->reaching[$key])) {
			return $this->reaching[$key];
		}

		self::$reachingComputed++;
		$in = [self::ENTRY => [-1 => true]];
		$work = [self::ENTRY => true];
		while ($work !== []) {
			$block = array_key_first($work);
			unset($work[$block]);
			$start = $in[$block] ?? [];
			$state = $start;
			$end = $this->ends[$block] ?? null;
			foreach ($this->blocks[$block] as $offset => $index) {
				if ($end !== null && $offset > $end) {
					break;
				}

				$this->apply($index, $name, $state, $assumptions, $throughs);
			}

			$targets = [];
			foreach ($end !== null ? [self::EXIT] : $this->successors[$block] as $successor) {
				$targets[] = [$successor, $state];
			}

			if (isset($this->throws[$block])) {
				// An exception may leave the block before or after any of its effects.
				$targets[] = [$this->throws[$block], $start + $state];
			}

			foreach ($targets as [$successor, $out]) {
				$known = $in[$successor] ?? null;
				$joined = $known === null ? $out : $known + $out;
				if ($known === null || count($joined) !== count($known)) {
					$in[$successor] = $joined;
					$work[$successor] = true;
				}
			}
		}

		return $this->reaching[$key] = $in;
	}

	/**
	 * @param array<int, true> $state
	 */
	private function apply(int $index, string $name, array &$state, ?Assumptions $assumptions, bool $throughs): void
	{
		if ($index <= self::OPERATION) {
			$tier = $assumptions !== null
				? $assumptions->tierAt($this->operations[self::OPERATION - $index], $name)
				: null;
			if ($tier === Tier::CERTAIN) {
				$state = [$index => true];
			} elseif ($tier === Tier::POSSIBLE) {
				$state[$index] = true;
			}

			return;
		}

		if ($index < 0) {
			return;
		}

		$effect = $this->effects[$index];
		if (
			$effect->getTier() === Tier::NEVER
			|| ($assumptions !== null && $this->replaced($effect, $name, $assumptions))
		) {
			return;
		}

		$kind = $effect->getKind();
		$effectName = $effect->getName();
		if ($effectName === $name) {
			$certain = $effect->getTier() === Tier::CERTAIN || isset($this->definite[$index]);
			if (
				($kind === VariableEffect::WRITE && $certain)
				|| $kind === VariableEffect::UPDATE
				|| $kind === VariableEffect::UNSET
				|| $kind === VariableEffect::BIND
				|| (
					$kind === VariableEffect::EXPOSED
					&& ($effect->getReason()->is(Reason::GLOBAL) || $effect->getReason()->is(Reason::STATIC))
				)
			) {
				$state = [$index => true];
			} elseif ($kind === VariableEffect::WRITE || $kind === VariableEffect::MAY_WRITE) {
				if (isset($this->defining[$index])) {
					// A variable passed by reference exists after the call (PHP creates it as null).
					$this->undefined($state, true);
				}

				$state[$index] = true;
			} elseif ($kind === VariableEffect::WRITE_THROUGH && !$effect->getReason()->is(Reason::UNSET)) {
				// A write through an undefined (or unset) variable defines it (`$a[] = 1`; unset() of its offset does
				// not); through a defined one it modifies the value the earlier write gave.
				$defined = false;
				foreach ($state as $known => $_) {
					if (!$this->isUndefining($known)) {
						$defined = true;
					}
				}

				if ($this->undefined($state, $certain)) {
					$state[$index + self::DEFINED] = true;
				}

				if ($defined && $throughs) {
					$state[$index] = true;
				}
			}

			return;
		}

		if ($effectName !== null) {
			return;
		}

		if ($effect->getVariable() === null) {
			if ($kind === VariableEffect::MAY_WRITE) {
				$state[$index] = true;
			}
		} elseif (isset(self::REBINDING[$kind]) || $kind === VariableEffect::MAY_WRITE) {
			$state[$index] = true;
		}
	}

	// Whether a known write leaves the variable undefined: the body's entry, an unset (an assumed operation's write
	// counts as one, as it always has for a write through).
	private function isUndefining(int $known): bool
	{
		return $known < 0
			|| ($known < self::DEFINED && $this->effects[$known]->getKind() === VariableEffect::UNSET);
	}

	// Whether the variable may be undefined in the state; with $remove, it no longer is.

	/**
	 * @param array<int, true> $state
	 */
	private function undefined(array &$state, bool $remove): bool
	{
		$undefined = false;
		foreach ($state as $known => $_) {
			if ($this->isUndefining($known)) {
				$undefined = true;
				if ($remove) {
					unset($state[$known]);
				}
			}
		}

		return $undefined;
	}

	// How surely an effect changes the variable: NEVER when it does not.
	private function change(int $index, VariableEffect $effect, string $name, bool $throughs): int
	{
		$kind = $effect->getKind();
		if ($effect->getTier() === Tier::NEVER || $effect->getPoint()->isEntry()) {
			return Tier::NEVER;
		}

		$certain = $effect->getTier() === Tier::CERTAIN || isset($this->definite[$index]);
		if ($effect->getName() === $name) {
			if (
				isset(self::REBINDING[$kind])
				|| ($throughs && $kind === VariableEffect::WRITE_THROUGH)
				|| (
					$kind === VariableEffect::EXPOSED
					&& ($effect->getReason()->is(Reason::GLOBAL) || $effect->getReason()->is(Reason::STATIC))
				)
			) {
				return $certain ? Tier::CERTAIN : Tier::POSSIBLE;
			}

			return $kind === VariableEffect::MAY_WRITE ? Tier::POSSIBLE : Tier::NEVER;
		}

		if ($effect->getName() !== null) {
			return Tier::NEVER;
		}

		if ($effect->getVariable() === null) {
			return $kind === VariableEffect::MAY_WRITE ? Tier::POSSIBLE : Tier::NEVER;
		}

		return isset(self::REBINDING[$kind]) || $kind === VariableEffect::MAY_WRITE
			|| ($throughs && $kind === VariableEffect::WRITE_THROUGH)
				? Tier::POSSIBLE
				: Tier::NEVER;
	}

	/**
	 * @return array<string, true> the variables a reference may change behind the body's effects
	 */
	private function aliased(): array
	{
		if ($this->aliased !== null) {
			return $this->aliased;
		}

		$this->aliased = [];
		foreach ($this->effects as $effect) {
			$name = $effect->getName();
			$reason = $effect->getReason();
			if (
				$name !== null
				&& (
					$effect->getKind() === VariableEffect::BIND
					|| (
						$effect->getKind() === VariableEffect::EXPOSED
						&& (
							$reason->is(Reason::GLOBAL)
							|| $reason->is(Reason::STATIC)
							|| $reason->is(Reason::CLOSURE_USE, 'byReference')
						)
					)
				)
			) {
				$this->aliased[$name] = true;
			}
		}

		return $this->aliased;
	}

	// Whether an assumption about the operation the effect happens at replaces it for the variable.
	private function replaced(VariableEffect $effect, string $name, Assumptions $assumptions): bool
	{
		$effectName = $effect->getName();
		if ($effectName !== $name && ($effectName !== null || $effect->getVariable() !== null)) {
			return false;
		}

		return $assumptions->tierAt($effect->getPoint()->getNode(), $name) !== null;
	}

	private function assumed(?Assumptions $assumptions): ?Assumptions
	{
		if ($assumptions === null || $assumptions->isEmpty()) {
			return null;
		}

		$id = spl_object_id($assumptions);
		if (($this->assumed[$id] ?? null) === $assumptions) {
			return $assumptions;
		}

		foreach ($assumptions->operations() as $operation) {
			if ($this->operationPositions($operation) === []) {
				throw new LogicException('An assumption names a node that is no call, include or eval of the body.');
			}
		}

		return $this->assumed[$id] = $assumptions;
	}

	/**
	 * @return list<int>
	 */
	private function operationPositions(Node $operation): array
	{
		if ($this->operationIndexes === null) {
			$this->operationIndexes = [];
			foreach ($this->operations as $index => $known) {
				$this->operationIndexes[spl_object_id($known)] = $index;
			}
		}

		$index = $this->operationIndexes[spl_object_id($operation)] ?? null;
		if ($index === null || $this->operations[$index] !== $operation) {
			return [];
		}

		$positions = [];
		foreach ($this->blocks as $block => $steps) {
			foreach ($steps as $offset => $step) {
				if ($step === self::OPERATION - $index) {
					$positions[] = $block * self::BLOCK + $offset;
				}
			}
		}

		return $positions;
	}

	private function indexOf(VariableEffect $effect): int
	{
		if ($this->indexes === null) {
			$this->indexes = [];
			foreach ($this->effects as $index => $known) {
				$this->indexes[spl_object_id($known)] = $index;
			}
		}

		$index = $this->indexes[spl_object_id($effect)] ?? null;
		if ($index === null || $this->effects[$index] !== $effect) {
			throw new LogicException('The effect is not of the body.');
		}

		return $index;
	}

	// Whether a path leads from position $from to position $to without passing $avoid or an effect in $cuts.

	/**
	 * @param array<int, array<int, true>> $cuts
	 */
	private function reach(int $from, int $to, ?int $avoid = null, array $cuts = []): bool
	{
		$fromBlock = intdiv($from, self::BLOCK);
		$fromOffset = $from % self::BLOCK;
		if ($this->ends !== [] && $this->afterNeverCall($fromBlock, $fromOffset)) {
			return false;
		}

		$toBlock = intdiv($to, self::BLOCK);
		$toOffset = $to % self::BLOCK;
		if ($fromBlock === $toBlock && $toOffset >= $fromOffset) {
			return !$this->blocked($fromBlock, $fromOffset, $toOffset, $avoid, $cuts);
		}

		$work = [];
		if (isset($this->throws[$fromBlock]) && !$this->blocked($fromBlock, $fromOffset, $fromOffset, $avoid, [])) {
			$work[] = $this->throws[$fromBlock];
		}

		foreach ($this->next($fromBlock, $fromOffset, $avoid, $cuts) as $successor) {
			$work[] = $successor;
		}

		$seen = [];
		while ($work !== []) {
			$block = array_pop($work);
			if (isset($seen[$block])) {
				continue;
			}

			$seen[$block] = true;
			if ($block === $toBlock) {
				if (!$this->blocked($block, 0, $toOffset, $avoid, $cuts)) {
					return true;
				}

				continue;
			}

			if (isset($this->throws[$block]) && !$this->blocked($block, 0, 0, $avoid, [])) {
				$work[] = $this->throws[$block];
			}

			foreach ($this->next($block, 0, $avoid, $cuts) as $successor) {
				$work[] = $successor;
			}
		}

		return false;
	}

	// Whether a position runs only after a call that never returns (in its block after it, or in a block nothing else
	// leads to): no path starts there.
	private function afterNeverCall(int $block, int $offset): bool
	{
		if ($offset > ($this->ends[$block] ?? self::BLOCK)) {
			return true;
		}

		if ($this->cutOff === null) {
			$this->cutOff = $this->reachable(false);
			foreach ($this->reachable(true) as $live => $_) {
				unset($this->cutOff[$live]);
			}
		}

		return isset($this->cutOff[$block]);
	}

	/**
	 * @return array<int, true>
	 */
	private function reachable(bool $ends): array
	{
		$seen = [];
		$work = [self::ENTRY];
		while ($work !== []) {
			$block = array_pop($work);
			if (isset($seen[$block])) {
				continue;
			}

			$seen[$block] = true;
			if (isset($this->throws[$block])) {
				$work[] = $this->throws[$block];
			}

			foreach ($ends && isset($this->ends[$block]) ? [self::EXIT] : $this->successors[$block] as $successor) {
				$work[] = $successor;
			}
		}

		return $seen;
	}

	// The blocks a path entering the block at the offset continues to: its successors, or the body's exit after a call
	// that never returns.

	/**
	 * @param array<int, array<int, true>> $cuts
	 * @return list<int>
	 */
	private function next(int $block, int $offset, ?int $avoid, array $cuts): array
	{
		$end = $this->ends[$block] ?? null;
		if ($end !== null && $end >= $offset) {
			return $this->blocked($block, $offset, $end, $avoid, $cuts, false) ? [] : [self::EXIT];
		}

		return $this->blocked(
			$block,
			$offset,
			count($this->blocks[$block]),
			$avoid,
			$cuts,
		)
			? []
			: $this->successors[$block];
	}

	/**
	 * @param array<int, array<int, true>> $cuts
	 */
	private function blocked(int $block, int $from, int $to, ?int $avoid, array $cuts, bool $ends = true): bool
	{
		$end = $ends ? $this->ends[$block] ?? null : null;
		if ($end !== null && $end >= $from && $end < $to) {
			return true;
		}

		if ($avoid !== null && intdiv($avoid, self::BLOCK) === $block) {
			$offset = $avoid % self::BLOCK;
			if ($offset >= $from && $offset <= $to) {
				return true;
			}
		}

		foreach ($cuts[$block] ?? [] as $offset => $_) {
			if ($offset >= $from && $offset < $to) {
				return true;
			}
		}

		return false;
	}

}
