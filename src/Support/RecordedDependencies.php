<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PHPStan\Dependency\Dependencies;
use PHPStan\Dependency\DependencyResolver;
use function array_fill_keys;
use function is_array;
use function is_string;
use function ksort;
use const SORT_STRING;

/**
 * What a walk of PHPStan depended on, as its result cache resolves it: the files with their content hashes and the
 * installed packages with their versions, kept with the walk's answer and checked before it is reused.
 *
 * @phpstan-type Recorded array{files: array<string, string>, packages: array<string, string>}
 */
final class RecordedDependencies
{

	private DependencyResolver $resolver;

	/** @var array<string, true> */
	private array $analysedFiles = [];

	private FileHashes $hashes;

	private FileReplacement $replacement;

	private InstalledPackages $packages;

	public function __construct(
		DependencyResolver $resolver,
		InstalledPackages $packages,
		?FileReplacement $replacement = null
	)
	{
		$this->replacement = $replacement ?? new FileReplacement();
		$this->resolver = $resolver;
		$this->packages = $packages;
		$this->hashes = new FileHashes($this->replacement);
	}

	/**
	 * Starts a build over the files, which hashes every file again; a dependency on one of them is recorded by its content.
	 *
	 * @param list<string> $files
	 */
	public function reset(array $files): void
	{
		$this->analysedFiles = array_fill_keys($files, true);
		$this->hashes = new FileHashes($this->replacement);
	}

	/**
	 * @return Recorded
	 */
	public function resolve(?Dependencies $dependencies): array
	{
		$resolved = $this->resolver->resolveFileDependencies($dependencies, $this->analysedFiles);
		$files = [];
		foreach ([...$resolved->getFileDependencies(), ...$resolved->getUsedTraitFileDependencies()] as $file) {
			$files[$file] = $this->hashes->of($file);
		}

		$packages = [];
		foreach ($resolved->getPackageDependencies() as $package) {
			$packages[$package] = $this->packages->versionOf($package);
		}

		ksort($files, SORT_STRING);
		ksort($packages, SORT_STRING);

		return ['files' => $files, 'packages' => $packages];
	}

	/**
	 * @param mixed $recorded
	 */
	public function unchanged($recorded): bool
	{
		if (!is_array($recorded) || !is_array($recorded['files'] ?? null) || !is_array($recorded['packages'] ?? null)) {
			return false; // @codeCoverageIgnore malformed dependencies in a cache file
		}

		foreach ($recorded['files'] as $file => $hash) {
			if (!is_string($file) || $this->hashes->of($file) !== $hash) {
				return false;
			}
		}

		foreach ($recorded['packages'] as $package => $version) {
			if (!is_string($package) || $this->packages->versionOf($package) !== $version) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param list<Recorded> $all
	 * @return Recorded
	 */
	public static function union(array $all): array
	{
		$union = ['files' => [], 'packages' => []];
		foreach ($all as $recorded) {
			$union['files'] += $recorded['files'];
			$union['packages'] += $recorded['packages'];
		}

		ksort($union['files'], SORT_STRING);
		ksort($union['packages'], SORT_STRING);

		return $union;
	}

}
