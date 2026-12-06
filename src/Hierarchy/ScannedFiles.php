<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Hierarchy;

use FilesystemIterator;
use SplFileInfo;
use UnexpectedValueException;
use function array_keys;
use function dirname;
use function in_array;
use function is_dir;
use function is_file;
use function ksort;
use function realpath;
use function rtrim;
use function strlen;
use function strncmp;
use function strtolower;
use const DIRECTORY_SEPARATOR;
use const SORT_STRING;

/**
 * The files the class hierarchy index reads: the configured paths (excluded paths included: they are the closed
 * project's code whatever the command line analyses), scanFiles and scanDirectories (code PHPStan is told exists), and
 * the test paths of TestCode (test doubles live there), never a Composer vendor directory (a directory holding
 * composer/installed.php) nor PHPStan's tmpDir. Only files with one of PHPStan's fileExtensions.
 *
 * @internal
 */
final class ScannedFiles
{

	/** @var list<string> */
	private array $paths;

	/** @var list<string> */
	private array $extensions;

	/** @var list<string> */
	private array $skipped;

	/** @var list<string>|null */
	private ?array $files = null;

	private int $listedDirectories = 0;

	/**
	 * @param list<string> $paths
	 * @param list<string> $extensions
	 * @param list<string> $skipped
	 */
	public function __construct(array $paths, array $extensions = ['php'], array $skipped = [])
	{
		$this->paths = $paths;
		$this->extensions = [];
		foreach ($extensions as $extension) {
			$this->extensions[] = strtolower($extension);
		}

		$this->skipped = [];
		foreach ($skipped as $path) {
			$real = realpath($path);
			if ($real !== false) {
				$this->skipped[] = rtrim($real, '/\\');
			}
		}
	}

	/**
	 * @param list<string> $paths
	 * @param list<string> $scanFiles
	 * @param list<string> $scanDirectories
	 * @param list<string> $testPaths
	 * @param list<string> $fileExtensions
	 */
	public static function create(
		array $paths,
		array $scanFiles,
		array $scanDirectories,
		array $testPaths,
		array $fileExtensions,
		string $tmpDir
	): self
	{
		$all = [];
		foreach ([$paths, $scanFiles, $scanDirectories, $testPaths] as $list) {
			foreach ($list as $path) {
				$all[] = $path;
			}
		}

		return new self($all, $fileExtensions, [$tmpDir]);
	}

	/**
	 * @return list<string>
	 */
	public function files(): array
	{
		if ($this->files !== null) {
			return $this->files;
		}

		$files = [];
		foreach ($this->paths as $path) {
			$real = realpath($path);
			if ($real === false || $this->isSkipped($real)) {
				continue;
			}

			if (is_file($real)) {
				if (!self::isInVendor($real)) {
					$files[$real] = true;
				}

				continue;
			}

			if (!is_dir($real) || self::isVendor($real)) {
				continue;
			}

			foreach ($this->walk($real) as $file) {
				$files[$file] = true;
			}
		}

		ksort($files, SORT_STRING);

		return $this->files = array_keys($files);
	}

	public function listedDirectories(): int
	{
		return $this->listedDirectories;
	}

	/**
	 * @return list<string>
	 */
	private function walk(string $directory): array
	{
		$files = [];
		$this->listedDirectories++;
		try {
			$entries = new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS);
		} catch (UnexpectedValueException $e) {
			return [];
		}

		foreach ($entries as $entry) {
			if (!$entry instanceof SplFileInfo) {
				continue;
			}

			$path = $entry->getPathname();
			if ($entry->isDir()) {
				if ($entry->isLink() || self::isVendor($path) || $this->isSkipped($path)) {
					continue;
				}

				foreach ($this->walk($path) as $file) {
					$files[] = $file;
				}

				continue;
			}

			if ($entry->isFile() && in_array(strtolower($entry->getExtension()), $this->extensions, true)) {
				$real = $entry->getRealPath();
				$files[] = $real === false ? $path : $real;
			}
		}

		return $files;
	}

	private function isSkipped(string $path): bool
	{
		foreach ($this->skipped as $skipped) {
			if ($path === $skipped || strncmp($path, $skipped . DIRECTORY_SEPARATOR, strlen($skipped) + 1) === 0) {
				return true;
			}
		}

		return false;
	}

	private static function isInVendor(string $file): bool
	{
		for ($directory = dirname($file); dirname($directory) !== $directory; $directory = dirname($directory)) {
			if (self::isVendor($directory)) {
				return true;
			}
		}

		return false;
	}

	private static function isVendor(string $directory): bool
	{
		return is_file($directory . '/composer/installed.php') || is_file($directory . '/composer/installed.json');
	}

}
