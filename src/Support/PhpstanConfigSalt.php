<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use Composer\InstalledVersions;
use FilesystemIterator;
use OriPhpstan\Trace\GivenPaths;
use PHPStan\DependencyInjection\Container;
use PHPStan\Php\PhpVersion;
use PHPStan\Reflection\BetterReflection\SourceStubber\ExtensionVersionProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function array_key_exists;
use function array_shift;
use function array_unique;
use function array_values;
use function assert;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function ksort;
use function realpath;
use function serialize;
use function sha1;
use function sha1_file;
use function sort;
use function strrpos;
use function substr;
use const PHP_VERSION_ID;
use const SORT_REGULAR;
use const SORT_STRING;

/**
 * What PHPStan's own result-cache metadata (ResultCacheManager::getMeta()) holds about the configuration types depend
 * on, without what names one run and without the meta extensions.
 */
final class PhpstanConfigSalt
{

	/** Sets of paths: a respelling of the same set (order, duplicates, a symlink) is the same configuration. */
	private const PATH_SET_PARAMETERS = [
		['paths'],
		['orisai', 'trace', 'testPaths'],
		['orisai', 'trace', 'additionalTestPaths'],
	];

	private Container $container;

	private ?string $salt = null;

	/** @var list<string> */
	private array $saltFiles;

	/** @var list<string> */
	private array $saltDigests;

	private TokenFactsStore $tokenFacts;

	private RuntimeOnlySymbols $runtimeOnlySymbols;

	private InferenceInputs $inputs;

	/**
	 * @param list<string> $saltFiles files outside the configuration types depend on (the models of traced bodies)
	 * @param list<string> $saltDigests digests of other inputs outside the configuration (the include resolvers)
	 */
	public function __construct(
		Container $container,
		array $saltFiles = [],
		array $saltDigests = [],
		?TokenFactsStore $tokenFacts = null,
		?RuntimeOnlySymbols $runtimeOnlySymbols = null,
		?InferenceInputs $inputs = null
	)
	{
		$this->container = $container;
		$this->saltFiles = $saltFiles;
		$this->saltDigests = $saltDigests;
		$this->tokenFacts = $tokenFacts ?? new TokenFactsStore();
		$this->runtimeOnlySymbols = $runtimeOnlySymbols ?? new RuntimeOnlySymbols();
		$this->inputs = $inputs ?? new InferenceInputs($container);
	}

	public function get(): string
	{
		return $this->salt ??= sha1(serialize($this->components()));
	}

	/**
	 * @return array<string, mixed>
	 */
	private function components(): array
	{
		$parameters = $this->inputs->parameters();
		$parameters['paths'] = $this->paths();
		foreach (self::PATH_SET_PARAMETERS as $path) {
			self::normalisePaths($parameters, $path);
		}

		return [
			'php' => PHP_VERSION_ID,
			'phpVersionForAnalysis' => $this->container->getByType(PhpVersion::class)->getVersionId(),
			// @phpstan-ignore phpstanApi.classConstant, phpstanApi.method (the versions selecting the stubs PHPStan reflects internal symbols from)
			'stubExtensionVersions' => $this->container->getByType(ExtensionVersionProvider::class)->getCacheKey(),
			'mentionedRuntimeOnlySymbols' => $this->mentionedRuntimeOnlySymbols(),
			'parameters' => $parameters,
			'installed' => self::installed(),
			'files' => $this->inputs->files(),
			'definitions' => $this->inputs->definitions(),
			'extensionFiles' => $this->inputs->extensions()['files'],
			'saltFiles' => self::hashed($this->saltFiles),
			'saltDigests' => $this->saltDigests,
		];
	}

	/**
	 * @return list<string>
	 */
	private function paths(): array
	{
		$given = [];
		foreach (['analysedPaths', 'paths'] as $parameter) {
			$given[$parameter] = [];
			foreach ($this->container->getParameter($parameter) as $path) {
				assert(is_string($path));
				$given[$parameter][] = $path;
			}
		}

		return (new GivenPaths($given['analysedPaths'], $given['paths']))->get();
	}

	/**
	 * @return list<string>
	 */
	private function mentionedRuntimeOnlySymbols(): array
	{
		$symbols = $this->runtimeOnlySymbols->names();
		if ($symbols === []) {
			return [];
		}

		$files = [];
		foreach ($this->paths() as $path) {
			if (is_file($path)) {
				$files[] = $path;
			} elseif (is_dir($path)) {
				$iterator = new RecursiveIteratorIterator(
					new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
				);
				foreach ($iterator as $file) {
					if (
						$file instanceof SplFileInfo
						&& $file->isFile()
						&& substr(
							$file->getFilename(),
							-4,
						) === '.php'
					) {
						$files[] = $file->getPathname();
					}
				}
			}
		}

		$mentioned = [];
		foreach ($symbols as $symbol) {
			// PHP 7.4 lexes a qualified name in pieces, so a namespaced symbol is looked for by its last one.
			$separator = strrpos($symbol, '\\');
			$name = $separator === false ? $symbol : substr($symbol, $separator + 1);
			foreach ($files as $file) {
				if ($this->tokenFacts->mentions($file, $name)) {
					$mentioned[] = $symbol;

					break;
				}
			}
		}

		$this->tokenFacts->flush();

		return $mentioned;
	}

	/**
	 * @param list<string> $files
	 * @return array<string, string>
	 */
	private static function hashed(array $files): array
	{
		$hashes = [];
		foreach ($files as $file) {
			$hashes[$file] = is_file($file) ? (string) sha1_file($file) : '';
		}

		ksort($hashes);

		return $hashes;
	}

	/**
	 * @param array<mixed> $parameters
	 * @param list<string> $path
	 */
	private static function normalisePaths(array &$parameters, array $path): void
	{
		$key = array_shift($path);
		if ($key === null || !isset($parameters[$key]) || !is_array($parameters[$key])) {
			return;
		}

		if ($path !== []) {
			self::normalisePaths($parameters[$key], $path);

			return;
		}

		$paths = [];
		foreach ($parameters[$key] as $value) {
			$real = is_string($value) ? realpath($value) : false;
			$paths[] = $real === false ? $value : $real;
		}

		$paths = array_values(array_unique($paths, SORT_REGULAR));
		sort($paths);
		$parameters[$key] = $paths;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function installed(): array
	{
		$installs = [];
		foreach (InstalledVersions::getAllRawData() as $install) {
			$root = $install['root']['name'];
			$versions = $install['versions'];
			if (array_key_exists($root, $versions)) {
				unset($versions[$root]);
			}

			ksort($versions, SORT_STRING);
			$installs[] = $versions;
		}

		return $installs;
	}

}
