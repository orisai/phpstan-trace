<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use Throwable;
use function class_exists;
use function interface_exists;
use function is_a;
use function trait_exists;

/**
 * The runtime answer for a class an analysed template or a configured service names, where the analysis loads it: a
 * class whose loading throws (a missing parent, interface or trait) answers as one that does not exist.
 */
final class RuntimeClasses
{

	/**
	 * @phpstan-assert-if-true class-string $name
	 */
	public static function isClass(string $name): bool
	{
		try {
			return class_exists($name);
		} catch (Throwable $e) {
			return false;
		}
	}

	/**
	 * @phpstan-assert-if-true class-string $name
	 */
	public static function isClassOrInterface(string $name): bool
	{
		try {
			return class_exists($name) || interface_exists($name);
		} catch (Throwable $e) {
			return false;
		}
	}

	/**
	 * @phpstan-assert-if-true class-string $name
	 */
	public static function isClassLike(string $name): bool
	{
		try {
			return class_exists($name) || interface_exists($name) || trait_exists($name);
		} catch (Throwable $e) {
			return false;
		}
	}

	/**
	 * @phpstan-assert-if-true class-string $class
	 */
	public static function isA(string $class, string $parent): bool
	{
		try {
			return is_a($class, $parent, true);
		} catch (Throwable $e) {
			return false;
		}
	}

}
