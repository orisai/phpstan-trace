<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PHPStan\File\FileHelper;
use function preg_match;
use function strlen;
use function strncasecmp;
use function strncmp;
use function substr;
use const DIRECTORY_SEPARATOR;

/**
 * Compares and names paths alike on every operating system: what a path looks like decides, never the running system.
 */
final class FilePaths
{

	private static ?FileHelper $helper = null;

	private function __construct()
	{
	}

	/**
	 * @return string with slashes and without `.` and `..`
	 */
	public static function normalized(string $path): string
	{
		return self::helper()->normalizePath($path, '/');
	}

	/** Whether a path names a file without a directory to start from. */
	public static function isAbsolute(string $path): bool
	{
		return preg_match('~^(?:[/\\\\]|[a-z]:(?:[/\\\\]|$)|[a-z0-9+.-]+://)~i', $path) === 1;
	}

	/**
	 * @return string as PHPStan names the files it analyses
	 */
	public static function absolute(string $directory, string $path, string $separator = DIRECTORY_SEPARATOR): string
	{
		return self::helper()->normalizePath(self::isAbsolute($path) ? $path : $directory . '/' . $path, $separator);
	}

	/**
	 * @return string with slashes: relative to the directory for a file in it, else the normalized path
	 */
	public static function relative(string $directory, string $file): string
	{
		$directory = self::normalized($directory);
		$file = self::normalized($file);

		return self::isIn($directory, $file) ? substr($file, strlen($directory) + 1) : $file;
	}

	/**
	 * Of directories the innermost one which is the file or holds it.
	 *
	 * @template TKey of array-key
	 * @param array<TKey, string> $directories normalized paths
	 * @param string $file a normalized path
	 * @return TKey|null the key of the directory
	 */
	public static function innermost(array $directories, string $file)
	{
		$found = null;
		$foundLength = -1;
		foreach ($directories as $key => $directory) {
			$length = strlen($directory);
			if ($length > $foundLength && ($file === $directory || self::isIn($directory, $file))) {
				$found = $key;
				$foundLength = $length;
			}
		}

		return $found;
	}

	/**
	 * Names of files differ by case on a system without drives only.
	 */
	private static function isIn(string $directory, string $file): bool
	{
		$length = strlen($directory) + 1;

		return substr($directory, 1, 1) === ':'
			? strncasecmp($file, $directory . '/', $length) === 0
			: strncmp($file, $directory . '/', $length) === 0;
	}

	private static function helper(): FileHelper
	{
		return self::$helper ??= new FileHelper('/');
	}

}
