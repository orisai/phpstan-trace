<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Hierarchy;

use PHPStan\Analyser\ResultCache\ResultCacheValueExtension;
use function strlen;
use function substr;

/**
 * What the class hierarchy index says of a class, for the files whose analysis read it (Finality): a subclass added in
 * any scanned file, a new file included, changes the value, so a "no subclass" answer is re-asked. The key is the
 * lowercase class name, with Finality::TESTS appended for an answer counting test code and then Finality::WRITES for one
 * reading the properties the subclasses write (HierarchyAnswer::getWritesDigest()). A key ending in Finality::ALIASES is
 * the resolution of a name (ClassHierarchy::aliasDigest()).
 */
final class ClassHierarchyValueExtension implements ResultCacheValueExtension
{

	private ClassHierarchy $hierarchy;

	public function __construct(ClassHierarchy $hierarchy)
	{
		$this->hierarchy = $hierarchy;
	}

	public function getValue(string $key): string
	{
		if (substr($key, -strlen(Finality::ALIASES)) === Finality::ALIASES) {
			return $this->hierarchy->aliasDigest(substr($key, 0, -strlen(Finality::ALIASES)));
		}

		$writes = substr($key, -strlen(Finality::WRITES)) === Finality::WRITES;
		if ($writes) {
			$key = substr($key, 0, -strlen(Finality::WRITES));
		}

		$withTests = substr($key, -strlen(Finality::TESTS)) === Finality::TESTS;
		$class = $withTests ? substr($key, 0, -strlen(Finality::TESTS)) : $key;

		$answer = $this->hierarchy->answer($class, $withTests);

		return $writes ? $answer->getWritesDigest() : $answer->getDigest();
	}

	public function keyToResultCache(string $key): string
	{
		return $key;
	}

	public function keyFromResultCache(string $storedKey): string
	{
		return $storedKey;
	}

}
