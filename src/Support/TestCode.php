<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use function array_key_exists;
use function file_get_contents;
use function getenv;
use function is_array;
use function is_file;
use function is_string;
use function json_decode;
use function realpath;
use function rtrim;
use function strlen;
use function strncmp;
use const DIRECTORY_SEPARATOR;

/**
 * Whether code in test files (testPaths, by default the root package's autoload-dev paths, and additionalTestPaths)
 * counts as evidence for an area: by default not in a project, whose tests are probes, and in a library, unless the area's option says.
 */
final class TestCode
{

	private bool $excluded;

	/** @var list<string> */
	private array $paths = [];

	/** @var array<string, bool> */
	private array $tests = [];

	private FileReplacement $replacement;

	/**
	 * @param list<string>|null $testPaths
	 * @param list<string> $additionalTestPaths
	 */
	public function __construct(
		?bool $counted,
		?array $testPaths,
		PackageType $packageType,
		ProjectInstalledVersions $installed,
		string $currentWorkingDirectory,
		?FileReplacement $replacement = null,
		array $additionalTestPaths = []
	)
	{
		$this->replacement = $replacement ?? new FileReplacement();
		$this->excluded = !($counted ?? $packageType->get() !== PackageType::PROJECT);
		foreach ([...($testPaths ?? []), ...$additionalTestPaths] as $path) {
			$this->add($path, $currentWorkingDirectory);
		}

		if ($testPaths === null) {
			$this->addAutoloadDev($installed);
		}
	}

	public function isExcluded(string $file): bool
	{
		return $this->excluded && $this->isTest($file);
	}

	/**
	 * The real paths of test code.
	 *
	 * @return list<string>
	 */
	public function paths(): array
	{
		return $this->paths;
	}

	/** Whether the file is test code, whether its facts count or not. */
	public function isTest(string $file): bool
	{
		if ($this->paths === []) {
			return false;
		}

		if (array_key_exists($file, $this->tests)) {
			return $this->tests[$file];
		}

		$real = realpath($this->replacement->toProject($file));
		if ($real === false) {
			return $this->tests[$file] = false;
		}

		$test = false;
		foreach ($this->paths as $path) {
			if ($real === $path || strncmp($real, $path . DIRECTORY_SEPARATOR, strlen($path) + 1) === 0) {
				$test = true;

				break;
			}
		}

		return $this->tests[$file] = $test;
	}

	private function addAutoloadDev(ProjectInstalledVersions $installed): void
	{
		$root = $installed->getRootInstallPath();
		if ($root === null) {
			return;
		}

		$composerFile = getenv('COMPOSER');
		$file = $root . '/' . (is_string($composerFile) && $composerFile !== '' ? $composerFile : 'composer.json');
		if (!is_file($file)) {
			$file = $root . '/composer.json';
		}

		$content = is_file($file) ? file_get_contents($file) : false;
		$composer = $content === false ? null : json_decode($content, true);
		$autoload = is_array($composer) && is_array($composer['autoload-dev'] ?? null) ? $composer['autoload-dev'] : [];
		foreach (['psr-4', 'psr-0', 'classmap', 'files'] as $kind) {
			foreach (is_array($autoload[$kind] ?? null) ? $autoload[$kind] : [] as $paths) {
				foreach (is_array($paths) ? $paths : [$paths] as $path) {
					if (is_string($path)) {
						$this->add($path, $root);
					}
				}
			}
		}
	}

	private function add(string $path, string $base): void
	{
		$real = realpath(FilePaths::absolute($base, $path));
		if ($real !== false) {
			$this->paths[] = rtrim($real, '/\\');
		}
	}

}
