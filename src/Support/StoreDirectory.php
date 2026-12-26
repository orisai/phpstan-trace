<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use function dirname;
use function fclose;
use function flock;
use function fopen;
use function is_dir;
use function mkdir;
use const LOCK_EX;
use const LOCK_UN;

/**
 * The directory of a store several processes write, which any of them may be creating at the same time.
 */
final class StoreDirectory
{

	/**
	 * Creates the directory level by level.
	 *
	 * @return bool whether the directory exists now
	 */
	public static function create(string $directory): bool
	{
		if (is_dir($directory)) {
			return true;
		}

		$parent = dirname($directory);
		if ($parent !== $directory && !self::create($parent)) {
			return false;
		}

		// PHP 7.4's recursive mkdir() gives up at a level another process creates first, leaving the levels below missing.
		return @mkdir($directory) || is_dir($directory);
	}

	/**
	 * Runs the change of a store of the directory while no other process runs one of the same name.
	 *
	 * @param callable(): void $change reads the store and writes it back; not run where the directory cannot be created
	 */
	public static function change(string $directory, string $store, callable $change): void
	{
		if (!self::create($directory)) {
			return;
		}

		$lock = @fopen($directory . '/' . $store . '.lock', 'c');
		if ($lock !== false) {
			flock($lock, LOCK_EX);
		}

		try {
			$change();
		} finally {
			if ($lock !== false) {
				flock($lock, LOCK_UN);
				fclose($lock);
			}
		}
	}

}
