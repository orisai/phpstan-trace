<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use Composer\InstalledVersions;
use function array_key_exists;
use function phpversion;
use function realpath;
use function strlen;
use function strpos;
use function substr;
use function uksort;

/** The installed packages of every registered Composer install, by name and by the files they hold, never the root package. */
final class InstalledPackages
{

	/** @var array<string, string>|null */
	private ?array $versions = null;

	/** @var array<string, string>|null */
	private ?array $installPaths = null;

	/** @var array<string, string|null> */
	private array $ofFile = [];

	public function versionOf(string $package): string
	{
		if (strpos($package, 'ext-') === 0) {
			return (string) phpversion(substr($package, 4));
		}

		$this->load();

		return $this->versions[$package] ?? '';
	}

	public function packageOf(string $file): ?string
	{
		if (!array_key_exists($file, $this->ofFile)) {
			// Composer's autoloader names files through its own directory: vendor/composer/../foo/bar.
			$real = realpath($file);
			$this->ofFile[$file] = $this->find($real === false ? $file : $real);
		}

		return $this->ofFile[$file];
	}

	private function find(string $file): ?string
	{
		$this->load();
		foreach ($this->installPaths ?? [] as $path => $package) {
			if (strpos($file, $path . '/') === 0) {
				return $package;
			}
		}

		return null;
	}

	private function load(): void
	{
		if ($this->versions !== null) {
			return;
		}

		$versions = [];
		$installPaths = [];
		foreach (InstalledVersions::getAllRawData() as $install) {
			$root = $install['root']['name'];
			foreach ($install['versions'] as $name => $version) {
				$versions[$name] ??= $version['reference'] ?? $version['version'] ?? $version['pretty_version'] ?? '';
				$path = isset($version['install_path']) ? realpath($version['install_path']) : false;
				if ($name !== $root && $path !== false) {
					$installPaths[$path] ??= $name;
				}
			}
		}

		uksort($installPaths, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
		$this->versions = $versions;
		$this->installPaths = $installPaths;
	}

}
