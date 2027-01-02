<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use LogicException;
use OriPhpstan\Trace\Support\RuntimeClasses;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\OriPhpstan\Trace\Unit\Support\Fixtures\LoadedWithAWarning;
use function class_exists;
use function restore_error_handler;
use function set_error_handler;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function trigger_error;
use const E_USER_WARNING;

final class RuntimeClassesTest extends TestCase
{

	public function testWhatPhpWarnsOfWhileLoadingIsNotReported(): void
	{
		$reported = [];
		set_error_handler(static function (int $level, string $message) use (&$reported): bool {
			$reported[] = $message;

			return true;
		});

		try {
			self::assertFalse(class_exists(LoadedWithAWarning::class, false));
			self::assertTrue(RuntimeClasses::isClass(self::named(LoadedWithAWarning::class)));
			trigger_error('after the load', E_USER_WARNING);
		} finally {
			restore_error_handler();
		}

		self::assertSame(['after the load'], $reported);
	}

	public function testAClassWhoseLoadingThrowsDoesNotExist(): void
	{
		$loader = static function (string $class): void {
			throw new LogicException($class);
		};
		spl_autoload_register($loader);

		try {
			self::assertFalse(RuntimeClasses::isClass(self::named('Thrown')));
			self::assertFalse(RuntimeClasses::isClassOrInterface(self::named('Thrown')));
			self::assertFalse(RuntimeClasses::isClassLike(self::named('Thrown')));
			self::assertFalse(RuntimeClasses::isA(self::named('Thrown'), stdClass::class));
		} finally {
			spl_autoload_unregister($loader);
		}
	}

	private static function named(string $name): string
	{
		return $name;
	}

}
