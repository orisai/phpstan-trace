<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

/**
 * Whether a place holds the same object at a later point and what may have changed the objects it held at the earlier.
 */
final class ObjectChange
{

	private HeldObjects $from;

	private HeldObjects $to;

	private int $same;

	private int $modified;

	/** @var list<ObjectEvent> */
	private array $events;

	/**
	 * @param list<ObjectEvent> $events
	 */
	public function __construct(HeldObjects $from, HeldObjects $to, int $same, int $modified, array $events)
	{
		$this->from = $from;
		$this->to = $to;
		$this->same = $same;
		$this->modified = $modified;
		$this->events = $events;
	}

	public function getFrom(): HeldObjects
	{
		return $this->from;
	}

	public function getTo(): HeldObjects
	{
		return $this->to;
	}

	/**
	 * @return int CERTAIN when the place holds the one object on every path at both points, NEVER when it certainly
	 *     holds another, POSSIBLE otherwise
	 */
	public function getSame(): int
	{
		return $this->same;
	}

	/**
	 * @return int CERTAIN when every path between modifies the object, POSSIBLE when some may, NEVER when none can
	 */
	public function getModified(): int
	{
		return $this->modified;
	}

	/**
	 * The events between that may modify an object the place held at the earlier point.
	 *
	 * @return list<ObjectEvent>
	 */
	public function getEvents(): array
	{
		return $this->events;
	}

}
