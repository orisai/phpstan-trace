<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use LogicException;
use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use function count;
use function is_string;

/**
 * The identity facts of a body (VariableEffects::objects(), ScopeFacts::objects()): which objects each variable,
 * property or array element of a local may hold at a point, which places must or may hold one object, what happens to
 * each object (modifications through any alias, method calls, handing to calls, unknown code reaching it once escaped,
 * escapes, returns, clones), whether a place holds the same, unmodified object between two points, which copies are
 * discarded. Every answer is looked up from the state the build recorded before each position: no query evaluates
 * syntax. A body with `goto` is open: no object is known, every place may hold anything and may be modified.
 */
final class ObjectFacts
{

	private ControlFlow $flow;

	/** @var array<int, array<string, mixed>> */
	private array $before;

	/** @var array<string, LocalObject> */
	private array $objects;

	/** @var list<ObjectEvent> */
	private array $events;

	/** @var list<ObjectEvent> */
	private array $discarded;

	private bool $open;

	/** @var array<string, array<int, int>> */
	private array $created;

	/** @var array<string, list<ObjectEvent>>|null */
	private ?array $byObject = null;

	/**
	 * @param array<int, array<string, mixed>> $before
	 * @param array<string, LocalObject> $objects
	 * @param list<ObjectEvent> $events
	 * @param list<ObjectEvent> $discarded
	 * @param array<string, array<int, int>> $created
	 *
	 * @internal
	 */
	public function __construct(
		ControlFlow $flow,
		array $before,
		array $objects,
		array $events,
		array $discarded,
		bool $open,
		array $created = []
	)
	{
		$this->created = $created;
		$this->flow = $flow;
		$this->before = $before;
		$this->objects = $objects;
		$this->events = $events;
		$this->discarded = $discarded;
		$this->open = $open;
	}

	public function isOpen(): bool
	{
		return $this->open;
	}

	/**
	 * @return list<LocalObject> every object the body names (with the summaries of sites that ran again)
	 */
	public function objects(): array
	{
		$objects = [];
		foreach ($this->objects as $object) {
			$objects[] = $object;
		}

		return $objects;
	}

	public function object(string $id): ?LocalObject
	{
		return $this->objects[$id] ?? null;
	}

	/**
	 * The objects the place (a variable's name, or a Place of the body: `$a`, `$a->p`, `$a['k']`, `$this->p`) may
	 * hold before the node runs.
	 *
	 * @param string|Place $place
	 * @param Node|Point $at
	 */
	public function identitiesAt($place, $at): HeldObjects
	{
		$state = $this->stateAt($at);
		if ($state === null) {
			return new HeldObjects([], false);
		}

		return $this->held($this->idsIn($state, $place));
	}

	/**
	 * @param string|Place $a
	 * @param string|Place $b
	 * @param Node|Point $at
	 */
	public function mustAlias($a, $b, $at): bool
	{
		$state = $this->stateAt($at);
		if ($state === null) {
			return false;
		}

		$mine = $this->held($this->idsIn($state, $a))->single();
		$theirs = $this->held($this->idsIn($state, $b))->single();

		return $mine !== null && $mine === $theirs && !$mine->isSummary();
	}

	/**
	 * @param string|Place $a
	 * @param string|Place $b
	 * @param Node|Point $at
	 */
	public function mayAlias($a, $b, $at): bool
	{
		if ($this->open) {
			return true;
		}

		$state = $this->stateAt($at);
		if ($state === null) {
			return false;
		}

		return $this->overlap($state, $this->idsIn($state, $a), $this->idsIn($state, $b));
	}

	/**
	 * @param LocalObject|string $object
	 * @return list<ObjectEvent> everything that happens to the object (and to the other objects of its site)
	 */
	public function eventsOf($object): array
	{
		if ($this->byObject === null) {
			$this->byObject = [];
			foreach ($this->events as $event) {
				$this->byObject[ObjectFlow::base($event->getObject()->getId())][] = $event;
			}
		}

		$id = $object instanceof LocalObject ? $object->getId() : $object;

		return $this->byObject[ObjectFlow::base($id)] ?? [];
	}

	/**
	 * The events that may modify the object on a path between $from having run and $to running.
	 *
	 * @param LocalObject|string $object
	 * @param Node|Point $from
	 * @param Node|Point $to
	 * @return list<ObjectEvent>
	 */
	public function modificationsOf($object, $from, $to): array
	{
		$events = [];
		foreach ($this->eventsOf($object) as $event) {
			if (
				$event->isModification()
				&& $this->flow->passes(
					self::changes($event, false),
					$from,
					$to,
				) !== Tier::NEVER
			) {
				$events[] = $event;
			}
		}

		return $events;
	}

	/**
	 * Whether the place holds the same object at $to as at $from, and whether that object may be modified between
	 * (by an event of the objects it held at $from).
	 *
	 * @param string|Place $place
	 * @param Node|Point $from
	 * @param Node|Point $to
	 */
	public function modifiedBetween($place, $from, $to): ObjectChange
	{
		$early = $this->stateAt($from, true);
		$late = $this->stateAt($to);
		if ($this->open || $early === null || $late === null) {
			$unknown = new HeldObjects([], $this->open);

			return new ObjectChange(
				$unknown,
				$unknown,
				$this->open ? Tier::POSSIBLE : Tier::NEVER,
				$this->open ? Tier::POSSIBLE : Tier::NEVER,
				[],
			);
		}

		$heldFrom = $this->held($this->idsIn($early, $place));
		$heldTo = $this->held($this->idsIn($late, $place));
		$single = $heldFrom->single();
		if ($single !== null && $single === $heldTo->single() && !$single->isSummary()) {
			// The one object of its site at both points unless the site runs again between.
			$again = $this->flow->passes(self::sitePositions($this->created[$single->getId()] ?? []), $from, $to);
			$same = $again === Tier::NEVER ? Tier::CERTAIN : ($again === Tier::CERTAIN ? Tier::NEVER : Tier::POSSIBLE);
		} else {
			$same = $this->overlap($late, $this->idsIn($early, $place), $this->idsIn($late, $place))
				? Tier::POSSIBLE
				: Tier::NEVER;
		}

		$changes = [];
		$events = [];
		foreach ($heldFrom->objects() as $object) {
			foreach ($this->eventsOf($object) as $event) {
				if (!$event->isModification()) {
					continue;
				}

				$own = self::changes($event, $single === null || $single->isSummary());
				if ($this->flow->passes($own, $from, $to) === Tier::NEVER) {
					continue;
				}

				$events[] = $event;
				foreach ($own as $change) {
					$changes[] = $change;
				}
			}
		}

		$modified = $changes === [] ? Tier::NEVER : $this->flow->passes($changes, $from, $to);

		return new ObjectChange($heldFrom, $heldTo, $same, $modified, $events);
	}

	/**
	 * Whether the object has escaped before the node runs: it is reachable by code the body cannot see (stored outside,
	 * handed to a call that may keep it, returned, thrown, from outside in the first place).
	 *
	 * @param LocalObject|string $object
	 * @param Node|Point $before
	 */
	public function escapes($object, $before): int
	{
		if ($this->open) {
			return Tier::POSSIBLE;
		}

		$state = $this->stateAt($before);
		if ($state === null) {
			return Tier::NEVER;
		}

		$id = $object instanceof LocalObject ? $object->getId() : $object;
		/** @var array<string, int> $escaped */
		$escaped = $state['x'];

		return $escaped[$id] ?? Tier::NEVER;
	}

	/**
	 * The calls whose result is a copy of their receiver, which they do not modify, used as a statement: the copy is
	 * lost (`$url->withHost('x');`). The reason's detail says whether the result is surely a copy (`copy`) or may be the
	 * receiver (`copyOrReceiver`).
	 *
	 * @return list<ObjectEvent>
	 */
	public function discardedCopies(): array
	{
		return $this->discarded;
	}

	/**
	 * @param Node|Point $at
	 * @return array<string, mixed>|null
	 */
	private function stateAt($at, bool $after = false): ?array
	{
		if ($this->open) {
			return null;
		}

		$state = null;
		foreach ($after ? $this->flow->aliasesOf($this->flow->after($at)) : $this->flow->positionsBefore(
			$at,
		) as $position) {
			$known = $this->before[$position] ?? null;
			if ($known !== null) {
				$state = $state === null ? $known : self::union($state, $known);
			}
		}

		return $state;
	}

	/**
	 * @param array<string, mixed> $a
	 * @param array<string, mixed> $b
	 * @return array<string, mixed>
	 */
	private static function union(array $a, array $b): array
	{
		/** @var array<string, array<string, true>> $va */
		$va = $a['v'];
		/** @var array<string, array<string, true>> $vb */
		$vb = $b['v'];
		foreach ($vb as $name => $set) {
			$va[$name] = ($va[$name] ?? [ObjectFlow::NONE => true]) + $set;
		}

		$a['v'] = $va;
		/** @var array<string, array<string, array<string, true>>> $fa */
		$fa = $a['f'];
		/** @var array<string, array<string, array<string, true>>> $fb */
		$fb = $b['f'];
		foreach ($fb + $fa as $id => $_) {
			foreach (($fb[$id] ?? []) + ($fa[$id] ?? []) as $key => $__) {
				$fa[$id][$key] = ($fa[$id][$key] ?? [ObjectFlow::UNKNOWN => true])
					+ ($fb[$id][$key] ?? [ObjectFlow::UNKNOWN => true]);
			}
		}

		$a['f'] = $fa;
		/** @var array<string, int> $xa */
		$xa = $a['x'];
		/** @var array<string, int> $xb */
		$xb = $b['x'];
		foreach ($xa + $xb as $id => $_) {
			$xa[$id] = ($xa[$id] ?? null) === ($xb[$id] ?? null) ? $xa[$id] : Tier::POSSIBLE;
		}

		$a['x'] = $xa;
		$a['e'] = [];

		return $a;
	}

	/**
	 * @param array<string, mixed> $state
	 * @param string|Place $place
	 * @return array<string, true>
	 */
	private function idsIn(array $state, $place): array
	{
		/** @var array<string, array<string, true>> $variables */
		$variables = $state['v'];
		/** @var array<string, array<string, array<string, true>>> $fields */
		$fields = $state['f'];
		/** @var array<string, array<string, array<string, true>>> $elements */
		$elements = $state['e'];
		if (is_string($place)) {
			return $place === 'this' ? [LocalObject::THIS => true] : $variables[$place] ?? [ObjectFlow::NONE => true];
		}

		$base = $place->getBase();
		if (!$base instanceof Variable || !is_string($base->name)) {
			throw new LogicException('Only a place on a named variable is followed.');
		}

		$name = $base->name;
		$ids = $name === 'this' ? [LocalObject::THIS => true] : $variables[$name] ?? [ObjectFlow::NONE => true];
		$items = $name === 'this' ? null : $elements[$name] ?? null;
		foreach ($place->getSteps() as $step) {
			$key = $step->isDynamic() || $step->getKey() === null ? null : (string) $step->getKey();
			$next = [];
			if ($step->getKind() === PlaceStep::PROPERTY || $step->getKind() === PlaceStep::NULLSAFE_PROPERTY) {
				foreach (ObjectFlow::objectsOf($ids) as $id => $_) {
					$next += $key !== null
						? $fields[$id][$key] ?? [ObjectFlow::UNKNOWN => true]
						: [ObjectFlow::UNKNOWN => true];
				}

				if (isset($ids[ObjectFlow::NONE])) {
					$next[ObjectFlow::NONE] = true;
				}
			} elseif ($step->getKind() === PlaceStep::OFFSET && $items !== null && isset($ids[ObjectFlow::NONE])) {
				$next = $key !== null
					? ($items[$key] ?? [ObjectFlow::NONE => true]) + ($items[ObjectFlow::UNKNOWN] ?? [])
					: [ObjectFlow::UNKNOWN => true];
			} else {
				$next = [ObjectFlow::UNKNOWN => true];
			}

			$ids = $next;
			$items = null;
		}

		return $ids;
	}

	/**
	 * @param array<string, true> $ids
	 */
	private function held(array $ids): HeldObjects
	{
		if ($this->open) {
			return new HeldObjects([], true);
		}

		$objects = ObjectFlow::objectsOf($ids);
		$tier = count($ids) === 1 ? Tier::CERTAIN : Tier::POSSIBLE;
		$held = [];
		foreach ($objects as $id => $_) {
			$object = $this->objects[$id] ?? null;
			if ($object !== null) {
				$held[] = [$object, $tier];
			}
		}

		return new HeldObjects($held, count($objects) !== count($ids));
	}

	/**
	 * @param array<string, mixed> $state
	 * @param array<string, true> $a
	 * @param array<string, true> $b
	 */
	private function overlap(array $state, array $a, array $b): bool
	{
		/** @var array<string, int> $escaped */
		$escaped = $state['x'];
		$unknownA = isset($a[ObjectFlow::UNKNOWN]);
		$unknownB = isset($b[ObjectFlow::UNKNOWN]);
		$a = ObjectFlow::objectsOf($a);
		$b = ObjectFlow::objectsOf($b);
		foreach ($a as $id => $_) {
			if (isset($b[$id])) {
				return true;
			}
		}

		if (($unknownA && ($b !== [] || $unknownB)) || ($unknownB && $a !== [])) {
			foreach ([$a, $b] as $side) {
				foreach ($side as $id => $_) {
					if (isset($escaped[$id])) {
						return true;
					}
				}
			}

			return $unknownA && $unknownB;
		}

		foreach ($a as $mine => $_) {
			foreach ($b as $theirs => $_) {
				if (
					isset($escaped[$mine], $escaped[$theirs])
					&& (!$this->isFresh($mine) || !$this->isFresh($theirs))
				) {
					return true;
				}
			}
		}

		return false;
	}

	private function isFresh(string $id): bool
	{
		$object = $this->objects[$id] ?? null;

		return $object !== null && $object->isFresh();
	}

	/**
	 * @param array<int, int> $positions
	 * @return list<array{int, list<int>}>
	 */
	private static function sitePositions(array $positions): array
	{
		$changes = [];
		foreach ($positions as $position => $tier) {
			$changes[] = [$tier, [$position]];
		}

		return $changes;
	}

	/**
	 * @return list<array{int, list<int>}>
	 */
	private static function changes(ObjectEvent $event, bool $possible): array
	{
		$changes = [];
		foreach ($event->getPositions() as $position => $tier) {
			if ($tier !== Tier::NEVER) {
				$changes[] = [$possible ? Tier::POSSIBLE : $tier, [$position]];
			}
		}

		return $changes;
	}

}
