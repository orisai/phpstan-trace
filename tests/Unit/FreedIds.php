<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit;

use function spl_object_id;

/**
 * Creates objects until one takes a freed object's id (PHP reuses the most recently freed first) or a run of new ids
 * shows every freed id taken again.
 */
final class FreedIds
{

	/**
	 * @template T of object
	 * @param callable(): T $create allocating the one object it returns; made before the object is freed, or it takes the id
	 * @return T|null null when no created object takes the id
	 */
	public static function takenBy(int $id, callable $create): ?object
	{
		$created = [];
		$top = 0;
		$fresh = 0;
		while ($fresh < 1_000) {
			$object = $create();
			// @phpstan-ignore assign.unused (kept, so no object created frees its id)
			$created[] = $object;
			$objectId = spl_object_id($object);
			if ($objectId === $id) {
				return $object;
			}

			$fresh = $objectId === $top + 1 ? $fresh + 1 : 0;
			$top = $objectId > $top ? $objectId : $top;
		}

		return null;
	}

}
