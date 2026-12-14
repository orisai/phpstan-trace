<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use function get_object_vars;
use function implode;
use function is_int;
use function is_object;
use function spl_object_id;

/**
 * What the generated object bodies observe at their markers: the object each variable and its properties hold, the
 * site that created it and whether it is the latest of the site, and every object's properties at the time.
 */
final class ObjectProbe
{

	/**
	 * @var list<array{
	 *     marker: int,
	 *     objects: array<string, array{id: int, site: int, latest: bool}>,
	 *     fields: array<string, array<string, array{id: int, site: int, latest: bool}|null>>,
	 *     states: array<int, string>
	 * }>
	 */
	public static array $observations = [];

	/** @var array<int, object> */
	private static array $alive = [];

	/** @var array<int, int> */
	private static array $latest = [];

	public static function reset(): void
	{
		self::$observations = [];
		self::$alive = [];
		self::$latest = [];
	}

	public static function created(object $object): void
	{
		self::$alive[spl_object_id($object)] = $object;
		self::$latest[self::site($object)] = spl_object_id($object);
	}

	public static function observe(int $marker, object ...$objects): void
	{
		$observation = ['marker' => $marker, 'objects' => [], 'fields' => [], 'states' => []];
		foreach (['a', 'b', 'c', 'd'] as $index => $name) {
			$object = $objects[$index];
			$observation['objects'][$name] = self::describe($object);
			$properties = get_object_vars($object);
			foreach (['p', 'q'] as $property) {
				$held = $properties[$property] ?? null;
				$observation['fields'][$name][$property] = is_object($held) ? self::describe($held) : null;
			}
		}

		foreach (self::$alive as $id => $object) {
			$state = [];
			foreach (get_object_vars($object) as $property => $held) {
				$state[] = $property . '=' . (is_object($held) ? spl_object_id($held) : '-');
			}

			$observation['states'][$id] = implode(',', $state);
		}

		self::$observations[] = $observation;
	}

	/**
	 * @return array{id: int, site: int, latest: bool}
	 */
	private static function describe(object $object): array
	{
		$site = self::site($object);

		return [
			'id' => spl_object_id($object),
			'site' => $site,
			'latest' => $site >= 0 && (self::$latest[$site] ?? null) === spl_object_id($object),
		];
	}

	private static function site(object $object): int
	{
		$site = get_object_vars($object)['site'] ?? null;

		return is_int($site) ? $site : -1;
	}

}
