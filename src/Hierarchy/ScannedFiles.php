<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Hierarchy;

use FilesystemIterator;
use OriPhpstan\Trace\Support\FileReplacement;
use PHPStan\File\FileExcluder;
use SplFileInfo;
use UnexpectedValueException;
use function array_keys;
use function assert;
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
 * The files the class hierarchy index reads: those of PHPStan's fileExtensions in the configured paths, scanFiles,
 * scanDirectories and the test paths, outside Composer vendor directories, PHPStan's tmpDir and its scan exclusions.
 *
 * @internal
 */
final class ScannedFiles
{

	/** @var list<string> */
	private array $paths;

	private FileExcluder $scanExcluder;

	/** @var list<string> */
	private array $extensions;

	/** @var list<string> */
	private array $skipped;

	private FileReplacement $replacement;

	private int $listedDirectories = 0;

	/**
	 * @param list<string> $paths
	 * @param list<string> $extensions
	 * @param list<string> $skipped
	 */
	public function __construct(
		array $paths,
		FileExcluder $scanExcluder,
		array $extensions = ['php'],
		array $skipped = [],
		?FileReplacement $replacement = null
	)
	{
		$this->replacement = $replacement ?? new FileReplacement();
		$this->paths = $paths;
		$this->scanExcluder = $scanExcluder;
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
		string $tmpDir,
		FileExcluder $scanExcluder,
		?FileReplacement $replacement = null
	): self
	{
		$all = [];
		foreach ([$paths, $scanFiles, $scanDirectories, $testPaths] as $list) {
			foreach ($list as $path) {
				$all[] = $path;
			}
		}

		return new self($all, $scanExcluder, $fileExtensions, [$tmpDir], $replacement);
	}

	/**
	 * @return list<string>
	 */
	public function files(): array
	{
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

			foreach ($this->walk($real, rtrim($path, '/\\')) as $file) {
				$files[$file] = true;
			}
		}

		ksort($files, SORT_STRING);

		return $this->replacement->analysedFiles(array_keys($files));
	}

	public function listedDirectories(): int
	{
		return $this->listedDirectories;
	}

	/**
	 * @return list<string>
	 */
	private function walk(string $directory, string $walked): array
	{
		$files = [];
		$this->listedDirectories++;
		try {
			$entries = new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS);
		} catch (UnexpectedValueException $e) { // @codeCoverageIgnore IO: a directory cannot be opened
			return []; // @codeCoverageIgnore IO: a directory cannot be opened
		}

		foreach ($entries as $entry) {
			assert($entry instanceof SplFileInfo);

			$path = $entry->getPathname();
			$walkedPath = $walked . DIRECTORY_SEPARATOR . $entry->getFilename();
			if ($entry->isDir()) {
				if ($entry->isLink() || self::isVendor($path) || $this->isSkipped($path)) {
					continue;
				}

				foreach ($this->walk($path, $walkedPath) as $file) {
					$files[] = $file;
				}

				continue;
			}

			if (
				$entry->isFile()
				&& in_array(strtolower($entry->getExtension()), $this->extensions, true)
				// @phpstan-ignore phpstanApi.method (the predicate PHPStan's own scan of the directory applies)
				&& !$this->scanExcluder->isExcludedFromAnalysing($walkedPath)
			) {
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
