<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use Composer\Autoload\ClassLoader;
use OriPhpstan\Trace\Hierarchy\ClassHierarchy;
use OriPhpstan\Trace\Hierarchy\DeclarationScanner;
use PHPStan\Cache\Cache;
use function file_get_contents;
use function is_array;
use function strpos;
use function strtolower;
use function token_get_all;
use const PHP_VERSION_ID;

/**
 * The parent, interfaces and traits a class of the scanned files or of Composer's autoloader names, read from the tokens
 * of its file once for every process.
 *
 * @internal
 */
final class ClassAncestors
{

	/** Bumped whenever DeclarationScanner answers differently for the same tokens. */
	private const FORMAT_VERSION = 1;

	private ClassHierarchy $hierarchy;

	private FileHashes $hashes;

	private ?Cache $cache;

	/** @var array<string, array<string, list<string>|null>> */
	private array $ofFile = [];

	public function __construct(ClassHierarchy $hierarchy, FileHashes $hashes, ?Cache $cache = null)
	{
		$this->hierarchy = $hierarchy;
		$this->hashes = $hashes;
		$this->cache = $cache;
	}

	/**
	 * @return list<string>|null null where only PHPStan can tell whether the class exists
	 */
	public function ancestorsOf(string $className): ?array
	{
		return $this->hierarchy->ancestorsOf($className) ?? $this->autoloaded($className);
	}

	/**
	 * @return list<string>|null
	 */
	private function autoloaded(string $className): ?array
	{
		foreach (ClassLoader::getRegisteredLoaders() as $loader) {
			$file = $loader->findFile($className);
			// PHPStan reads a polyfill by the PHP version analysed.
			if ($file !== false && strpos($file, 'polyfill') === false) {
				$classes = $this->ofFile[$file] ??= $this->stored($file);

				return $classes[strtolower($className)] ?? null;
			}
		}

		return null;
	}

	/**
	 * @return array<string, list<string>|null> by the name in lower case, null of a class declared more than once
	 */
	private function stored(string $file): array
	{
		$hash = $this->hashes->ofContent($file);
		$key = 'orisai-trace-class-ancestors-' . $file;
		$version = self::FORMAT_VERSION . '-' . PHP_VERSION_ID . '-' . $hash;
		$stored = $this->cache === null ? null : $this->cache->load($key, $version);
		if (is_array($stored)) {
			/** @var array<string, list<string>|null> $stored */
			return $stored;
		}

		$source = (string) @file_get_contents($this->hashes->getReplacement()->toAnalysed($file));
		$classes = DeclarationScanner::ancestorsIn(@token_get_all($source));
		if ($this->cache !== null) {
			$this->cache->save($key, $version, $classes);
		}

		return $classes;
	}

}
