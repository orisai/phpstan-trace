<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PhpParser\Parser;
use PHPStan\Dependency\Dependencies;
use PHPStan\Dependency\DependencyResolver;
use function array_fill_keys;
use function is_array;
use function is_string;
use function ksort;
use const SORT_STRING;

/**
 * What a walk of PHPStan depended on: the files with their records (FileRecords), the installed packages with their
 * versions.
 *
 * @phpstan-type Recorded array{files: array<string, string>, packages: array<string, string>}
 */
final class RecordedDependencies
{

	private DependencyResolver $resolver;

	/** @var array<string, true> */
	private array $analysedFiles = [];

	private FileRecords $records;

	private FileReplacement $replacement;

	private InstalledPackages $packages;

	private ExtensionReads $extensionReads;

	private Parser $parser;

	private bool $constructorsInferred;

	/**
	 * @param Parser $parser the one PHPStan reads the analysed files by
	 * @param bool $constructorsInferred PHPStan's inferPrivatePropertyTypeFromConstructor
	 */
	public function __construct(
		DependencyResolver $resolver,
		InstalledPackages $packages,
		ExtensionReads $extensionReads,
		Parser $parser,
		bool $constructorsInferred,
		?FileReplacement $replacement = null
	)
	{
		$this->parser = $parser;
		$this->replacement = $replacement ?? new FileReplacement();
		$this->resolver = $resolver;
		$this->packages = $packages;
		$this->extensionReads = $extensionReads;
		$this->constructorsInferred = $constructorsInferred;
		$this->records = $this->freshRecords();
	}

	/**
	 * Starts a build over the files, which hashes every file again; a dependency on one of them is recorded by its content.
	 *
	 * @param list<string> $files
	 */
	public function reset(array $files): void
	{
		$this->analysedFiles = array_fill_keys($files, true);
		$this->records = $this->freshRecords();
	}

	/**
	 * Runs a walk, everything asked of its scopes included, and records what it depended on. A walk run within it is
	 * recorded on its own.
	 *
	 * @template T
	 * @param callable(): array{T, Dependencies|null} $walk
	 * @return array{T, Recorded}
	 */
	public function record(callable $walk): array
	{
		[[$result, $dependencies], $values] = $this->extensionReads->during($walk);
		$resolved = $this->resolver->resolveFileDependencies($dependencies, $this->analysedFiles);
		$bodies = $this->extensionReads->files($values, $resolved->getClassReflections());
		// The bodies of a trait are walked with the class using it.
		$files = array_fill_keys([...$resolved->getUsedTraitFileDependencies(), ...($bodies ?? [])], '');
		foreach ($files as $file => $_) {
			$files[$file] = $this->records->ofContent($file);
		}

		foreach ($resolved->getFileDependencies() as $file) {
			$files[$file] ??= $bodies === null
				? $this->records->ofContent($file)
				: $this->records->ofDeclarations($file);
		}

		$packages = [];
		foreach ($resolved->getPackageDependencies() as $package) {
			$packages[$package] = $this->packages->versionOf($package);
		}

		ksort($files, SORT_STRING);
		ksort($packages, SORT_STRING);

		return [$result, ['files' => $files, 'packages' => $packages]];
	}

	/**
	 * @param mixed $recorded
	 */
	public function unchanged($recorded): bool
	{
		if (!is_array($recorded) || !is_array($recorded['files'] ?? null) || !is_array($recorded['packages'] ?? null)) {
			return false; // @codeCoverageIgnore malformed dependencies in a cache file
		}

		foreach ($recorded['files'] as $file => $record) {
			if (!is_string($file) || !$this->records->isCurrent($file, $record)) {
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
	 * @return Recorded one that is unchanged only while each of them is, where they are all of one state of the files
	 */
	public static function union(array $all): array
	{
		$files = [];
		$packages = [];
		foreach ($all as $recorded) {
			foreach ($recorded['files'] as $file => $record) {
				$files[$file] = isset($files[$file]) ? FileRecords::join($files[$file], $record) : $record;
			}

			$packages += $recorded['packages'];
		}

		ksort($files, SORT_STRING);
		ksort($packages, SORT_STRING);

		return ['files' => $files, 'packages' => $packages];
	}

	private function freshRecords(): FileRecords
	{
		return new FileRecords(
			new FileHashes($this->replacement),
			$this->packages,
			$this->parser,
			$this->constructorsInferred,
		);
	}

}
