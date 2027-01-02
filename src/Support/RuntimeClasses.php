<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use Throwable;
use function class_exists;
use function interface_exists;
use function is_a;
use function restore_error_handler;
use function set_error_handler;
use function trait_exists;

/**
 * The runtime answer for a class the analysis loads because a template or a configured service names it: a class whose
 * loading throws does not exist, and what PHP warns of meanwhile is dropped: only the loading process would report it.
 */
final class RuntimeClasses
{

	/**
	 * @phpstan-assert-if-true class-string $name
	 */
	public static function isClass(string $name): bool
	{
		return self::load(static fn (): bool => class_exists($name));
	}

	/**
	 * @phpstan-assert-if-true class-string $name
	 */
	public static function isClassOrInterface(string $name): bool
	{
		return self::load(static fn (): bool => class_exists($name) || interface_exists($name));
	}

	/**
	 * @phpstan-assert-if-true class-string $name
	 */
	public static function isClassLike(string $name): bool
	{
		return self::load(static fn (): bool => class_exists($name) || interface_exists($name) || trait_exists($name));
	}

	/**
	 * @phpstan-assert-if-true class-string $class
	 */
	public static function isA(string $class, string $parent): bool
	{
		return self::load(static fn (): bool => is_a($class, $parent, true));
	}

	/**
	 * @param callable(): bool $ask
	 */
	private static function load(callable $ask): bool
	{
		set_error_handler(static fn (): bool => true);

		try {
			return $ask();
		} catch (Throwable $e) {
			return false;
		} finally {
			restore_error_handler();
		}
	}

}
