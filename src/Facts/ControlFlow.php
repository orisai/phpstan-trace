<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use LogicException;
use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use function array_key_first;
use function array_keys;
use function array_pop;
use function asort;
use function count;
use function implode;
use function intdiv;
use function ksort;
use function sort;
use function spl_object_id;

/**
 * The order a body runs its effects in at the syntax tier: blocks of effects run in order, with the blocks that may
 * follow each, answered from the structure built with the effects; each variable's reaching writes are computed once.
 */
final class ControlFlow
{

	public const ENTRY = 0;

	public const EXIT = 1;

	public const IMPLICIT_EXIT = 2;

	public const BLOCK = 1_048_576;

	/**
	 * A block's step below -1 is an operation (a call, an include, an eval) without an effect of its own: OPERATION
	 * for the first of the body, one less for each next.
	 */
	public const OPERATION = -2;

	/** A reaching write's key for a write through that defined the variable: the effect's index and this. */
	private const DEFINED = 1 << 40;

	/** The answers kept for the next variable the same writes reach. */
	private const KEPT_ANSWERS = 1_024;

	/** The writes and blocks kept of the variables asked about, some megabytes. */
	private const KEPT_WRITES = 1 << 17;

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

	/** @var array{array<int, int>, array<int, list<int>>}|null a step => where it is, and a step of a copied block => its other positions */
	private ?array $positions = null;

	/** @var array{array<string, list<int>>, list<int>}|null the effects that may happen, by the variable's name, and those on any variable */
	private ?array $changing = null;

	/** The joins of the blocks, those a block's exceptions go through (numbered after the blocks) between them. */
	private ?BlockJoins $joins = null;

	/**
	 * @var array<string, array{
	 *     array<int, array<int, int>>,
	 *     array{list<int>, list<int>, list<int>},
	 *     array<int, array<int, true>>,
	 *     array<int, array<int, true>>
	 * }>
	 */
	private array $reaching = [];

	private int $keptWrites = 0;

	/** @var array<string, ReachingWrites> by whether throughs are listed, the number of partial reasons and the writes */
	private array $answers = [];

	/** @var array<int, Assumptions> the assumptions asked with, validated and kept so their ids stay theirs */
	private array $assumed = [];

	/** @var array<int, int> block => the offset of the first call in it that never returns */
	private array $ends = [];

	/** @var list<array{Node, string, int, string|null, list<int>|null, list<array{int, int}>}> */
	private array $terminations;

	/** @var array<int, list<int>> block => where the path continues after the operation ending it, of a termination that states it */
	private array $endTargets = [];

	/** @var array<int, int> block => its throw edge, dropped because a termination ending it states where it goes */
	private array $droppedThrows = [];

	/** @var array<int, true> blocks whose throw edge carries only their start: they lead only to such a termination */
	private array $throwsAtStart = [];

	/** @var array<int, true> may-writes of by-reference arguments, which define the variable */
	private array $defining = [];

	/** @var array<int, int> block => its copy, of a loop head whose first iteration surely runs */
	private array $copies = [];

	/** @var array<int, int> copy => the loop (of $copyMaps) it is a copy of a block of */
	private array $copyLoops = [];

	/** @var list<array<int, int>> each copied loop's blocks => their copies */
	private array $copyMaps = [];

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
	 *     conditions: array<int, array{Node, string, list<array{int, int, bool}>, Node|null}>,
	 *     loops: array<int, array{Node, int, int, int, int, int, int}>,
	 *     tryRegions: list<array{list<array{int, list<string>}>, int|null, int|null, array{int, string}|null}>,
	 *     operationTries: array<int, array{int, string}>,
	 *     open: bool
	 * } $flow
	 * @param list<array{Node, string, int, string|null, list<int>|null, list<array{int, int}>}> $terminations the
	 *     operations a consumer states as terminating: the kind of each one's stopping point, how surely a catch of
	 *     the body takes it, the class it throws, the blocks its path continues in (null: the exit, its block's throw
	 *     edge kept), the edges its path adds (from the end of a finally block it runs)
	 * @param array{defining?: array<int, true>, conditions?: array<int, int>, loops?: array<int, int>} $scope what
	 *     the scope tier decided besides the effects: by-reference may-writes, conditions (by node: CERTAIN always
	 *     true, NEVER always false) and loops (by their deciding node: CERTAIN the first iteration runs, NEVER none)
	 */
	public function __construct(
		Node $node,
		array $effects,
		array $flow,
		array $scope = [],
		array $terminations = []
	)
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
		$this->terminations = $terminations;
		$this->decide($flow['conditions'], $flow['loops'], $scope['conditions'] ?? [], $scope['loops'] ?? []);
		$ending = [];
		foreach ($terminations as [$operation, , , , $targets, $edges]) {
			$ending[] = [$operation, $targets];
			foreach ($edges as [$from, $to]) {
				$this->addEdge($from, $to);
			}
		}

		foreach ($ending as [$call, $targets]) {
			foreach ($this->operationPositions($call) as $position) {
				$block = intdiv($position, self::BLOCK);
				$offset = $position % self::BLOCK;
				if (!isset($this->ends[$block]) || $this->ends[$block] > $offset) {
					$this->ends[$block] = $offset;
					if ($targets === null) {
						unset($this->endTargets[$block]);
					} else {
						$this->endTargets[$block] = $this->inCopy($block, $targets);
					}
				}
			}
		}

		// A termination stating where its path goes is the only way out of its block: the positions before it in the
		// block throw nothing (in a try a position that may throw is a block of its own).
		foreach ($this->endTargets as $block => $_) {
			if (isset($this->throws[$block])) {
				$this->droppedThrows[$block] = $this->throws[$block];
				unset($this->throws[$block]);
			}
		}

		// An exception after the last effect of a block leading only to such a termination would be thrown by the
		// termination itself, so the block throws as before its effect only.
		if ($this->droppedThrows === []) {
			return;
		}

		foreach ($this->successors as $block => $successors) {
			if ($successors === [] || !isset($this->throws[$block]) || isset($this->ends[$block])) {
				continue;
			}

			foreach ($successors as $successor) {
				if (
					($this->ends[$successor] ?? null) !== 0
					|| ($this->droppedThrows[$successor] ?? null) !== $this->throws[$block]
				) {
					continue 2;
				}
			}

			$this->throwsAtStart[$block] = true;
		}
	}

	/** An edge of a termination's path, and its twin in a copy of the block's loop. */
	private function addEdge(int $from, int $to): void
	{
		$pairs = [[$from, $to]];
		$copy = $this->copies[$from] ?? null;
		if ($copy !== null) {
			$pairs[] = [$copy, $this->inCopy($copy, [$to])[0]];
		}

		foreach ($pairs as [$block, $target]) {
			foreach ($this->successors[$block] as $known) {
				if ($known === $target) {
					continue 2;
				}
			}

			$this->successors[$block][] = $target;
		}
	}

	/**
	 * @param list<int> $targets
	 * @return list<int> the targets as a path in the block goes to them: within a copied loop, its copies
	 */
	private function inCopy(int $block, array $targets): array
	{
		$loop = $this->copyLoops[$block] ?? null;
		if ($loop === null) {
			return $targets;
		}

		$mapped = [];
		foreach ($targets as $target) {
			$mapped[] = $this->copyMaps[$loop][$target] ?? $target;
		}

		return $mapped;
	}

	/**
	 * The scope tier's decisions applied: a surely entered loop gets a copy of its head without the zero-iteration
	 * path, a never entered one loses the way into its body, a dead outcome of a condition loses its edges, copies too.
	 *
	 * @param array<int, array{Node, string, list<array{int, int, bool}>, Node|null}> $labels
	 * @param array<int, array{Node, int, int, int, int, int, int}> $regions
	 * @param array<int, int> $conditions
	 * @param array<int, int> $loops
	 */
	private function decide(array $labels, array $regions, array $conditions, array $loops): void
	{
		$dead = [];
		$live = [];
		foreach ($loops as $id => $tier) {
			$loop = $regions[$id] ?? null;
			if ($loop === null || $tier === Tier::POSSIBLE) {
				continue;
			}

			[, $pre, $head, $end, $exit, $after, $body] = $loop;
			if ($tier === Tier::NEVER) {
				$dead[] = [$exit, $body];

				continue;
			}

			$map = [];
			for ($block = $head; $block < $end; $block++) {
				$map[$block] = count($this->blocks);
				$this->blocks[] = $this->blocks[$block];
				$this->successors[] = [];
			}

			foreach ($map as $block => $copy) {
				foreach ($this->successors[$block] as $successor) {
					if ($block !== $exit || $successor !== $after) {
						$this->successors[$copy][] = $map[$successor] ?? $successor;
					}
				}

				if (isset($this->throws[$block])) {
					$this->throws[$copy] = $map[$this->throws[$block]] ?? $this->throws[$block];
				}
			}

			foreach ($this->successors[$pre] as $index => $successor) {
				if ($successor === $head) {
					$this->successors[$pre][$index] = $map[$head];
				}
			}

			$this->copies += $map;
			foreach ($map as $copy) {
				$this->copyLoops[$copy] = count($this->copyMaps);
			}

			$this->copyMaps[] = $map;
		}

		foreach ($conditions as $id => $tier) {
			if ($tier === Tier::POSSIBLE || !isset($labels[$id])) {
				continue;
			}

			foreach ($labels[$id][2] as [$from, $to, $outcome]) {
				if ($outcome === ($tier === Tier::CERTAIN)) {
					$live[] = [$from, $to];
				} else {
					$dead[] = [$from, $to];
				}
			}
		}

		$removed = [];
		foreach ($dead as [$from, $to]) {
			$removed[$from][$to] = true;
			if (isset($this->copies[$from])) {
				$removed[$this->copies[$from]][$this->copies[$to] ?? $to] = true;
			}
		}

		foreach ($live as [$from, $to]) {
			unset($removed[$from][$to]);
			if (isset($this->copies[$from])) {
				unset($removed[$this->copies[$from]][$this->copies[$to] ?? $to]);
			}
		}

		foreach ($removed as $from => $targets) {
			$kept = [];
			foreach ($this->successors[$from] as $successor) {
				if (!isset($targets[$successor])) {
					$kept[] = $successor;
				}
			}

			$this->successors[$from] = $kept;
		}

		if ($this->copies === []) {
			return;
		}

		foreach ($this->happens as $index => $positions) {
			$aliased = [];
			foreach ($positions as $position) {
				foreach ($this->positionsOf($position) as $alias) {
					$aliased[] = $alias;
				}
			}

			$this->happens[$index] = $aliased;
		}
	}

	/**
	 * @return list<int> the position and its twin in a copy of its block
	 */
	private function positionsOf(int $position): array
	{
		$copy = $this->copies[intdiv($position, self::BLOCK)] ?? null;

		return $copy === null ? [$position] : [$position, $copy * self::BLOCK + $position % self::BLOCK];
	}

	/**
	 * @param Node|Point $at
	 * @return list<int>
	 */
	private function befores($at): array
	{
		return $this->positionsOf($this->before($at));
	}

	/**
	 * @param Node|Point $at
	 * @return list<int>
	 */
	private function afters($at): array
	{
		return $this->positionsOf($this->after($at));
	}

	public static function reachingComputed(): int
	{
		return self::$reachingComputed;
	}

	/** A body with `goto` is not followed: every answer is possible. */
	public function isOpen(): bool
	{
		return $this->open;
	}

	/**
	 * The writes of the variable that may be the last before the node runs (a variable read: before it is read).
	 *
	 * @param Node|Point $at
	 * @param Assumptions|null $assumptions an assumed operation writes as assumed instead of its own effects on the
	 *     variable
	 * @param bool $throughs a write through an offset or property of a defined value (`$a[] = 1`) is listed too, after
	 *     the write it modifies, which still reaches
	 */
	public function reachingWrites(
		$at,
		string $name,
		?Assumptions $assumptions = null,
		bool $throughs = false
	): ReachingWrites
	{
		return $this->reachingAt($this->befores($at), $name, $this->assumedOf($name, $assumptions), $throughs);
	}

	/** The writes of the variable that may be the last before the effect happens (of its own variable by default). */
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
			$this->assumedOf($name, $assumptions),
			$throughs,
		);
	}

	/**
	 * The writes of the variable that may be the last when the body ends: at its end, a return, an exit, a throw no
	 * catch of the body takes, a call that never returns (an exception a call throws past every catch is not an end).
	 */
	public function reachingWritesAtExit(
		string $name,
		?Assumptions $assumptions = null,
		bool $throughs = false
	): ReachingWrites
	{
		return $this->reachingAt([self::EXIT * self::BLOCK], $name, $this->assumedOf($name, $assumptions), $throughs);
	}

	/**
	 * The writes of the variable that may be the last where the stopping point (of this flow's stoppingPoints()) stops
	 * the body: a return's after its value, a throw's after the thrown value, the end after the last statement.
	 */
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

		$positions = [];
		foreach ($stop->getPositions() as $position) {
			foreach ($this->positionsOf($position) as $aliased) {
				$positions[] = $aliased;
			}
		}

		return $this->reachingAt($positions, $name, $this->assumedOf($name, $assumptions), $throughs);
	}

	/**
	 * Whether $to runs after $from has run: on every path from $from that ends the body normally or by return, throw
	 * or exit (CERTAIN), on some (POSSIBLE) or on none (NEVER).
	 *
	 * @param Node|Point $from after a return, throw or exit runs only a finally block or a catch it leads to
	 * @param Node|Point $to
	 */
	public function reaches($from, $to): int
	{
		$after = $this->stopsAt($from instanceof Point ? $from->getNode() : $from);
		if ($after === []) {
			$after = $this->afters($from);
		}

		$before = $this->befores($to);
		if (!$this->reachAny($after, $before)) {
			return Tier::NEVER;
		}

		if ($this->open) {
			return Tier::POSSIBLE;
		}

		return $this->reachAny($after, [self::EXIT * self::BLOCK], $before) ? Tier::POSSIBLE : Tier::CERTAIN;
	}

	/**
	 * @return list<int> where the node itself stops the body
	 */
	private function stopsAt(Node $node): array
	{
		$positions = [];
		foreach ($this->stops as [, $stopping, , $position]) {
			if ($stopping === $node) {
				$positions = [...$positions, ...$this->positionsOf($position)];
			}
		}

		return $positions;
	}

	/**
	 * Whether the node runs: on every path from the body's entry that ends it normally or by return, throw or exit
	 * (CERTAIN), on some (POSSIBLE), on none (NEVER: after a stopping point, in an arm the scope tier knows is dead).
	 *
	 * @param Node|Point $at
	 */
	public function runs($at): int
	{
		$before = $this->befores($at);
		if (!$this->reachAny([0], $before)) {
			return Tier::NEVER;
		}

		if ($this->open) {
			return Tier::POSSIBLE;
		}

		return $this->reachAny([0], [self::EXIT * self::BLOCK], $before) ? Tier::POSSIBLE : Tier::CERTAIN;
	}

	/**
	 * Whether $earlier has run whenever $at runs: on every path from the body's entry to $at (CERTAIN), on some, on
	 * none (or $at never runs: NEVER).
	 *
	 * @param Node|Point $earlier
	 * @param Node|Point $at
	 */
	public function ranBefore($earlier, $at): int
	{
		$after = $this->afters($earlier);
		$before = $this->befores($at);
		if (!$this->reachAny([0], $after) || !$this->reachAny($after, $before)) {
			return Tier::NEVER;
		}

		if ($this->open) {
			return Tier::POSSIBLE;
		}

		return $this->reachAny([0], $before, $after) ? Tier::POSSIBLE : Tier::CERTAIN;
	}

	/**
	 * Whether the variable is written, updated, unset, bound or may be written between $from having run and $to
	 * running: on every path (CERTAIN), on some, on none.
	 *
	 * @param Node|Point $from
	 * @param Node|Point $to
	 * @param bool $throughs writes through the variable count too
	 * @param Assumptions|null $assumptions an assumed operation changes it as assumed
	 */
	public function changedBetween(
		$from,
		$to,
		string $name,
		bool $throughs = false,
		?Assumptions $assumptions = null
	): int
	{
		$assumptions = $this->assumedOf($name, $assumptions);
		$after = $this->afters($from);
		$before = $this->befores($to);
		if (!$this->reachAny($after, $before)) {
			return Tier::NEVER;
		}

		if ($this->open) {
			return Tier::POSSIBLE;
		}

		$changes = [];
		foreach ($this->changing($name) as $index) {
			$effect = $this->effects[$index];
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

		$passed = $this->passing($changes, $after, $before);
		if ($passed === Tier::NEVER) {
			return isset($this->aliased()[$name]) ? Tier::POSSIBLE : Tier::NEVER;
		}

		return $passed;
	}

	/**
	 * Whether a path from $from having run to $to running passes one of the positions: CERTAIN when every path passes
	 * a position of a CERTAIN change, POSSIBLE when some path passes one, NEVER when none (or $to is not reached).
	 *
	 * @param list<array{int, list<int>}> $changes a tier and the positions it happens at
	 * @param Node|Point $from
	 * @param Node|Point $to
	 *
	 * @internal
	 */
	public function passes(array $changes, $from, $to): int
	{
		$after = $this->afters($from);
		$before = $this->befores($to);
		if (!$this->reachAny($after, $before)) {
			return Tier::NEVER;
		}

		if ($this->open) {
			return $changes === [] ? Tier::NEVER : Tier::POSSIBLE;
		}

		return $this->passing($changes, $after, $before);
	}

	/**
	 * @param list<array{int, list<int>}> $changes
	 * @param list<int> $after
	 * @param list<int> $before
	 */
	private function passing(array $changes, array $after, array $before): int
	{
		$cuts = [];
		$changed = false;
		foreach ($changes as [$change, $positions]) {
			foreach ($positions as $position) {
				if ($change === Tier::CERTAIN) {
					$cuts[intdiv($position, self::BLOCK)][$position % self::BLOCK] = true;
				}

				$changed = $changed
					|| ($this->reachAny($after, [$position]) && $this->reachAny([$position + 1], $before));
			}
		}

		if (!$changed) {
			return Tier::NEVER;
		}

		return $this->reachAny($after, $before, [], $cuts) ? Tier::POSSIBLE : Tier::CERTAIN;
	}

	/**
	 * @return array{
	 *     blocks: list<list<int>>,
	 *     successors: list<list<int>>,
	 *     throws: array<int, int>,
	 *     ends: array<int, int>,
	 *     endTargets: array<int, list<int>>,
	 *     throwsAtStart: array<int, true>,
	 *     stops: list<array{string, Node, int, int}>,
	 *     operations: list<Node>,
	 *     definite: array<int, true>,
	 *     open: bool
	 * } the structure as this flow follows it (the scope tier's decisions applied)
	 *
	 * @internal
	 */
	public function graph(): array
	{
		return [
			'blocks' => $this->blocks,
			'successors' => $this->successors,
			'throws' => $this->throws,
			'ends' => $this->ends,
			'endTargets' => $this->endTargets,
			'throwsAtStart' => $this->throwsAtStart,
			'stops' => $this->stops,
			'operations' => $this->operations,
			'definite' => $this->definite,
			'open' => $this->open,
		];
	}

	/**
	 * @param Node|Point $at
	 * @return list<int> the positions before the node runs
	 *
	 * @internal
	 */
	public function positionsBefore($at): array
	{
		return $this->befores($at);
	}

	/**
	 * @return list<int> the position and its twin in a copied loop head
	 *
	 * @internal
	 */
	public function aliasesOf(int $position): array
	{
		return $this->positionsOf($position);
	}

	/**
	 * @return list<StoppingPoint>
	 */
	public function stoppingPoints(): array
	{
		$stops = $this->stops;

		$thrown = [];
		foreach ($this->terminations as [$operation, $kind, $caught, $class]) {
			foreach ($this->operationPositions($operation) as $position) {
				$thrown[count($stops)] = $class;
				$stops[] = [$kind, $operation, $caught, $position];
			}
		}

		$points = [];
		foreach ($stops as $stop => [$kind, $node, $caught, $position]) {
			$positions = $this->positionsOf($position);
			if (!$this->reachAny([0], $positions)) {
				$runs = Tier::NEVER;
			} elseif ($this->open || $this->reachAny([0], [self::EXIT * self::BLOCK], $positions)) {
				$runs = Tier::POSSIBLE;
			} else {
				$runs = Tier::CERTAIN;
			}

			$points[] = new StoppingPoint($kind, $node, $caught, $runs, [$position], $thrown[$stop] ?? null);
		}

		return $points;
	}

	/** Whether the body evaluates the node (its own, not one of a function-like it declares). */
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
			foreach ($this->steps($name, $assumptions) as $steps) {
				foreach ($steps as $index) {
					$state = [];
					$this->apply($index, $name, $state, $assumptions, $throughs);
					$reaching += $state;
				}
			}
		} else {
			$reached = $this->in($name, $assumptions, $throughs);
			foreach ($positions as $position) {
				$block = intdiv($position, self::BLOCK);
				if (
					!$this->joins()->isReached($block)
					|| $position % self::BLOCK > ($this->ends[$block] ?? self::BLOCK)
				) {
					continue;
				}

				$state = $reached[2][$block] ?? $reached[3][$this->joins()->above($reached[1], $block)];
				foreach ($reached[0][$block] ?? [] as $offset => $index) {
					if ($offset >= $position % self::BLOCK) {
						break;
					}

					$this->apply($index, $name, $state, $assumptions, $throughs);
				}

				$reaching += $state;
			}
		}

		// Nothing below reads the name, so variables the same writes reach share one answer.
		$key = ($throughs ? 't' : '') . count($partial) . ':' . implode(',', array_keys($reaching));
		$known = $this->answers[$key] ?? null;
		if ($known !== null) {
			return $known;
		}

		if (count($this->answers) === self::KEPT_ANSWERS) {
			$this->answers = [];
		}

		return $this->answers[$key] = $this->answer($reaching, $partial, $throughs);
	}

	/**
	 * @param array<int, true> $reaching
	 * @param list<Reason> $partial
	 */
	private function answer(array $reaching, array $partial, bool $throughs): ReachingWrites
	{
		// A write through that defined the variable is a base write, one that modified a defined value is not; with
		// throughs, the only base write reaching is CERTAIN (on every path the value starts from it).
		$bases = [];
		$distinct = [];
		foreach (array_keys($reaching) as $index) {
			$effect = $index >= self::DEFINED ? $index - self::DEFINED : $index;
			$distinct[$effect] = true;
			if (
				$index >= self::DEFINED
				|| $index < 0
				|| $this->effects[$index]->getKind() !== VariableEffect::WRITE_THROUGH
			) {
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
	 * The writes reaching the blocks that may change the variable and those where such writes meet: any other block gets
	 * what the nearest of them above it leaves.
	 *
	 * @return array{
	 *     array<int, array<int, int>>,
	 *     array{list<int>, list<int>, list<int>},
	 *     array<int, array<int, true>>,
	 *     array<int, array<int, true>>
	 * } steps(), the blocks as BlockJoins::tree(), the writes reaching the start of each and those reaching its end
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
		$joins = $this->joins();
		$steps = $this->steps($name, $assumptions);
		$thrown = count($this->blocks);
		$setting = [];
		foreach ($steps as $block => $_) {
			if ($joins->isReached($block)) {
				$setting[] = $block;
				if (isset($this->throws[$block])) {
					$setting[] = $thrown + $block;
				}
			}
		}

		$meeting = $joins->of([BlockJoins::START, ...$setting]);
		$order = [];
		foreach ([...$setting, ...array_keys($meeting)] as $block) {
			$order[$block] = $joins->orderOf($block);
		}

		asort($order);
		$order[BlockJoins::START] = -1;
		$tree = $joins->tree($order);
		unset($order[BlockJoins::START]);
		$above = [];
		foreach ($tree[1] as $index => $block) {
			$above[$block] = $tree[1][$tree[2][$index]] ?? BlockJoins::START;
		}

		foreach ($meeting as $block => $sources) {
			foreach ($sources as $index => $source) {
				$meeting[$block][$index] = $joins->above($tree, $source);
			}
		}

		/** @var array<int, array<int, true>> $in */
		$in = [];
		/** @var array<int, array<int, true>> $out */
		$out = [BlockJoins::START => [-1 => true]];
		do {
			$changed = false;
			foreach ($order as $block => $_) {
				if ($block >= $thrown) {
					// An exception may leave the block before or after its one position.
					$state = isset($this->throwsAtStart[$block - $thrown])
						? $in[$block - $thrown]
						: $in[$block - $thrown] + $out[$block - $thrown];
				} else {
					$state = isset($meeting[$block]) ? $in[$block] ?? [] : $out[$above[$block]];
					foreach ($meeting[$block] ?? [] as $source) {
						$state += $out[$source] ?? [];
					}

					$in[$block] = $state;
					$end = $this->ends[$block] ?? self::BLOCK;
					foreach ($steps[$block] ?? [] as $offset => $index) {
						if ($offset > $end) {
							break;
						}

						$this->apply($index, $name, $state, $assumptions, $throughs);
					}
				}

				if (!isset($out[$block]) || count($out[$block]) !== count($state)) {
					$out[$block] = $state;
					$changed = true;
				}
			}
		} while ($changed && $meeting !== []);

		$kept = 4 * (count($steps) + count($order) + ($assumptions !== null ? count($assumptions->operations()) : 0));
		foreach ([$in, $out] as $states) {
			foreach ($states as $state) {
				$kept += count($state);
			}
		}

		$this->keptWrites += $kept;
		if ($this->keptWrites > self::KEPT_WRITES) {
			$this->reaching = [];
			$this->assumed = $assumptions !== null ? [spl_object_id($assumptions) => $assumptions] : [];
			$this->keptWrites = $kept;
		}

		return $this->reaching[$key] = [$steps, $tree, $in, $out];
	}

	private function joins(): BlockJoins
	{
		if ($this->joins !== null) {
			return $this->joins;
		}

		$edges = [];
		$thrown = count($this->blocks);
		foreach ($this->successors as $block => $successors) {
			$edges[$block] = isset($this->ends[$block]) ? $this->endTargets[$block] ?? [self::EXIT] : $successors;
			if (isset($this->throws[$block])) {
				$edges[$block][] = $thrown + $block;
				$edges[$thrown + $block] = [$this->throws[$block]];
			}
		}

		return $this->joins = new BlockJoins(self::ENTRY, $edges);
	}

	/**
	 * The effects that may change the variable, in the order of the body.
	 *
	 * @return list<int>
	 */
	private function changing(string $name): array
	{
		if ($this->changing === null) {
			$this->changing = [[], []];
			foreach ($this->effects as $index => $effect) {
				if ($effect->getTier() === Tier::NEVER) {
					continue;
				}

				$effectName = $effect->getName();
				if ($effectName === null) {
					$this->changing[1][] = $index;
				} else {
					$this->changing[0][$effectName][] = $index;
				}
			}
		}

		$indexes = $this->changing[0][$name] ?? [];
		if ($indexes === [] || $this->changing[1] === []) {
			return $indexes === [] ? $this->changing[1] : $indexes;
		}

		$indexes = [...$indexes, ...$this->changing[1]];
		sort($indexes);

		return $indexes;
	}

	/**
	 * The steps of each block that may change the variable.
	 *
	 * @return array<int, array<int, int>> block => offset => step, in the order they run
	 */
	private function steps(string $name, ?Assumptions $assumptions): array
	{
		$at = [];
		foreach ($this->changing($name) as $index) {
			foreach ($this->positionsOfStep($index) as $position) {
				$at[$position] = $index;
			}
		}

		if ($assumptions !== null) {
			foreach ($assumptions->operations() as $operation) {
				foreach ($this->operationPositions($operation) as $position) {
					$at[$position] = $this->blocks[intdiv($position, self::BLOCK)][$position % self::BLOCK];
				}
			}
		}

		ksort($at);
		$steps = [];
		foreach ($at as $position => $index) {
			$steps[intdiv($position, self::BLOCK)][$position % self::BLOCK] = $index;
		}

		return $steps;
	}

	/**
	 * @return list<int> the positions of a step, several where its block is copied
	 */
	private function positionsOfStep(int $step): array
	{
		if ($this->positions === null) {
			$this->positions = [[], []];
			foreach ($this->blocks as $block => $steps) {
				foreach ($steps as $offset => $known) {
					$position = $block * self::BLOCK + $offset;
					if (isset($this->positions[0][$known])) {
						$this->positions[1][$known][] = $position;
					} else {
						$this->positions[0][$known] = $position;
					}
				}
			}
		}

		$position = $this->positions[0][$step] ?? null;

		return $position === null ? [] : [$position, ...$this->positions[1][$step] ?? []];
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

	/**
	 * Whether a known write leaves the variable undefined: the body's entry, an unset (an assumed operation's write
	 * counts as one, as for a write through).
	 */
	private function isUndefining(int $known): bool
	{
		return $known < 0
			|| ($known < self::DEFINED && $this->effects[$known]->getKind() === VariableEffect::UNSET);
	}

	/**
	 * Whether the variable may be undefined in the state; with $remove, it is defined from then on.
	 *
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

	/** How surely an effect changes the variable: NEVER when it does not. */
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

	/** Whether an assumption about the operation the effect happens at replaces it for the variable. */
	private function replaced(VariableEffect $effect, string $name, Assumptions $assumptions): bool
	{
		$effectName = $effect->getName();
		if ($effectName !== $name && ($effectName !== null || $effect->getVariable() !== null)) {
			return false;
		}

		return $assumptions->tierAt($effect->getPoint()->getNode(), $name) !== null;
	}

	/** The assumptions where they say something of the variable: without it they change no answer about it. */
	private function assumedOf(string $name, ?Assumptions $assumptions): ?Assumptions
	{
		$assumptions = $this->assumed($assumptions);

		return $assumptions !== null && $assumptions->names($name) ? $assumptions : null;
	}

	private function assumed(?Assumptions $assumptions): ?Assumptions
	{
		if ($assumptions === null || $assumptions->operations() === []) {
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

		return $this->positionsOfStep(self::OPERATION - $index);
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

	/**
	 * Whether a path leads from one of the positions to one of the others without passing any of $avoid or an effect in
	 * $cuts.
	 *
	 * @param list<int> $from
	 * @param list<int> $to
	 * @param list<int> $avoid
	 * @param array<int, array<int, true>> $cuts
	 */
	private function reachAny(array $from, array $to, array $avoid = [], array $cuts = []): bool
	{
		foreach ($from as $start) {
			foreach ($to as $end) {
				if ($this->reach($start, $end, $avoid, $cuts)) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param list<int> $avoid
	 * @param array<int, array<int, true>> $cuts
	 */
	private function reach(int $from, int $to, array $avoid = [], array $cuts = []): bool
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

	/**
	 * Whether a position runs only after a call that never returns (in its block after it, or in a block nothing else
	 * leads to): no path starts there.
	 */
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
			} elseif (!$ends && isset($this->droppedThrows[$block])) {
				$work[] = $this->droppedThrows[$block];
			}

			$next = $ends && isset($this->ends[$block])
				? $this->endTargets[$block] ?? [self::EXIT]
				: $this->successors[$block];
			foreach ($next as $successor) {
				$work[] = $successor;
			}
		}

		return $seen;
	}

	/**
	 * The blocks a path entering the block at the offset continues to: its successors, or the body's exit after a call
	 * that never returns.
	 *
	 * @param list<int> $avoid
	 * @param array<int, array<int, true>> $cuts
	 * @return list<int>
	 */
	private function next(int $block, int $offset, array $avoid, array $cuts): array
	{
		$end = $this->ends[$block] ?? null;
		if ($end !== null && $end >= $offset) {
			return $this->blocked($block, $offset, $end, $avoid, $cuts, false)
				? []
				: $this->endTargets[$block] ?? [self::EXIT];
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
	 * @param list<int> $avoid
	 * @param array<int, array<int, true>> $cuts
	 */
	private function blocked(int $block, int $from, int $to, array $avoid, array $cuts, bool $ends = true): bool
	{
		$end = $ends ? $this->ends[$block] ?? null : null;
		if ($end !== null && $end >= $from && $end < $to) {
			return true;
		}

		foreach ($avoid as $position) {
			if (intdiv($position, self::BLOCK) === $block) {
				$offset = $position % self::BLOCK;
				if ($offset >= $from && $offset <= $to) {
					return true;
				}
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
