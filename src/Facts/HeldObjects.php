<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use function array_key_first;
use function count;

/**
 * The objects a place may hold at a point, each with how surely (CERTAIN only for the one object held on every path),
 * and whether it may hold something else (no object, a value the facts do not follow).
 */
final class HeldObjects
{

	/** @var array<string, array{LocalObject, int}> */
	private array $objects;

	private bool $other;

	/**
	 * @param list<array{LocalObject, int}> $objects
	 */
	public function __construct(array $objects, bool $other)
	{
		$this->objects = [];
		foreach ($objects as [$object, $tier]) {
			$this->objects[$object->getId()] = [$object, $tier];
		}

		$this->other = $other;
	}

	/**
	 * @return list<LocalObject>
	 */
	public function objects(): array
	{
		$objects = [];
		foreach ($this->objects as [$object]) {
			$objects[] = $object;
		}

		return $objects;
	}

	/**
	 * @param LocalObject|string $object
	 */
	public function tierOf($object): int
	{
		return $this->objects[$object instanceof LocalObject ? $object->getId() : $object][1] ?? Tier::NEVER;
	}

	public function mayHoldOther(): bool
	{
		return $this->other;
	}

	/** The object held on every path, null when there is none. */
	public function single(): ?LocalObject
	{
		if ($this->other || count($this->objects) !== 1) {
			return null;
		}

		[$object, $tier] = $this->objects[array_key_first($this->objects)];

		return $tier === Tier::CERTAIN ? $object : null;
	}

}
