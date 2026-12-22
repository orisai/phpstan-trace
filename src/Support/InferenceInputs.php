<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PHPStan\DependencyInjection\Container;
use PHPStan\DependencyInjection\NeonAdapter;
use ReflectionClass;
use Throwable;
use function array_key_exists;
use function array_keys;
use function array_shift;
use function array_slice;
use function count;
use function file_get_contents;
use function get_class;
use function in_array;
use function is_array;
use function is_file;
use function is_int;
use function is_object;
use function is_string;
use function ksort;
use function pathinfo;
use function preg_match;
use function preg_replace;
use function preg_split;
use function rtrim;
use function serialize;
use function sha1;
use function sha1_file;
use function str_replace;
use function strlen;
use function strncmp;
use function strpos;
use function strtolower;
use const PATHINFO_EXTENSION;
use const PREG_SPLIT_NO_EMPTY;
use const SORT_STRING;

/**
 * What the configuration gives PHPStan's inference, each input on its own, so a store's salt takes those its answers
 * depend on. Read once per process.
 */
final class InferenceInputs
{

	/** The tags of the extensions PHPStan's inference asks. */
	public const EXTENSION_TAGS = [
		'phpstan.broker.dynamicMethodReturnTypeExtension',
		'phpstan.broker.dynamicStaticMethodReturnTypeExtension',
		'phpstan.broker.dynamicFunctionReturnTypeExtension',
		'phpstan.broker.dynamicFunctionThrowTypeExtension',
		'phpstan.broker.dynamicMethodThrowTypeExtension',
		'phpstan.broker.dynamicStaticMethodThrowTypeExtension',
		'phpstan.broker.operatorTypeSpecifyingExtension',
		'phpstan.broker.unaryOperatorTypeSpecifyingExtension',
		'phpstan.broker.expressionTypeResolverExtension',
		'phpstan.broker.propertiesClassReflectionExtension',
		'phpstan.broker.methodsClassReflectionExtension',
		'phpstan.broker.allowedSubTypesClassReflectionExtension',
		'phpstan.functionParameterClosureTypeExtension',
		'phpstan.methodParameterClosureTypeExtension',
		'phpstan.staticMethodParameterClosureTypeExtension',
		'phpstan.functionParameterOutTypeExtension',
		'phpstan.methodParameterOutTypeExtension',
		'phpstan.staticMethodParameterOutTypeExtension',
		'phpstan.typeSpecifier.functionTypeSpecifyingExtension',
		'phpstan.typeSpecifier.methodTypeSpecifyingExtension',
		'phpstan.typeSpecifier.staticMethodTypeSpecifyingExtension',
		'phpstan.phpDoc.typeNodeResolverExtension',
		'phpstan.stubFilesExtension',
		'phpstan.stmtHandler',
		'phpstan.exprHandler',
	];

	/** Parameters naming one run. */
	private const RUN_PARAMETERS = [
		'analysedPaths',
		'analysedPathsFromConfig',
		'additionalConfigFiles',
		'allConfigFiles',
		'cliAutoloadFile',
		'currentWorkingDirectory',
		'debugMode',
		'env',
		'generateBaselineFile',
		'parametersNotInvalidatingCache',
		'productionMode',
		'resultCachePath',
		'rootDir',
		'singleReflectionFile',
		'singleReflectionInsteadOfFile',
		'sysGetTempDir',
		'tempDir',
		'tmpDir',
	];

	private const FILE_PARAMETERS = ['bootstrapFiles', 'stubFiles', 'scanFiles'];

	/** The sections of a configuration file read from the container instead, or naming other files. */
	private const CONTAINER_SECTIONS = ['includes', 'parameters', 'parametersSchema'];

	/** A line starting at the margin that opens no such section, whatever it is. */
	private const OTHER_SECTION_LINE = '~^(?![ \t\r\n#]|(?:includes|parameters|parametersSchema):)~m';

	private Container $container;

	private InstalledPackages $packages;

	/** @var array<string, string|null>|null */
	private ?array $files = null;

	/** @var array<string, string>|null */
	private ?array $definitions = null;

	/** @var array{files: array<string, string>, packages: array<string, string>}|null */
	private ?array $extensions = null;

	public function __construct(Container $container, ?InstalledPackages $packages = null)
	{
		$this->container = $container;
		$this->packages = $packages ?? new InstalledPackages();
	}

	/**
	 * The parameters without those naming one run and those of parametersNotInvalidatingCache, at any depth.
	 *
	 * @param list<string> $leftOut further top-level parameters the answers do not depend on
	 * @return array<string, mixed>
	 */
	public function parameters(array $leftOut = []): array
	{
		$parameters = $this->container->getParameters();
		$notInvalidating = $parameters['parametersNotInvalidatingCache'] ?? [];
		foreach ([...self::RUN_PARAMETERS, ...$leftOut] as $name) {
			unset($parameters[$name]);
		}

		if (is_array($notInvalidating)) {
			foreach ($notInvalidating as $path) {
				$path = is_array($path) ? $path : [$path];
				if (count($path) >= 2 && $path[0] === 'parameters') {
					self::without($parameters, array_slice($path, 1));
				}
			}
		}

		$inputs = [];
		foreach ($parameters as $name => $value) {
			$inputs[(string) $name] = $value;
		}

		ksort($inputs, SORT_STRING);

		return $inputs;
	}

	/**
	 * The content hashes of the bootstrap, stub and scanned files.
	 *
	 * @return array<string, string|null> null for a missing file
	 */
	public function files(): array
	{
		if ($this->files !== null) {
			return $this->files;
		}

		$files = [];
		foreach (self::FILE_PARAMETERS as $name) {
			foreach ($this->fileList($name) as $file) {
				$files[$file] = is_file($file) ? (string) sha1_file($file) : null;
			}
		}

		ksort($files, SORT_STRING);

		return $this->files = $files;
	}

	/**
	 * The digests of the configuration files' services and extensions: a file of parameters only (a baseline) has none.
	 *
	 * @return array<string, string>
	 */
	public function definitions(): array
	{
		if ($this->definitions !== null) {
			return $this->definitions;
		}

		$definitions = [];
		foreach ($this->fileList('allConfigFiles') as $file) {
			$digest = self::definitionsOf($file);
			if ($digest !== null) {
				$definitions[$file] = $digest;
			}
		}

		ksort($definitions, SORT_STRING);

		return $this->definitions = $definitions;
	}

	/**
	 * The classes of the extensions the inference asks, as classFiles() gives them.
	 *
	 * @return array{files: array<string, string>, packages: array<string, string>}
	 */
	public function extensions(): array
	{
		return $this->extensions ??= $this->classFiles($this->classesTagged(self::EXTENSION_TAGS));
	}

	/**
	 * @param list<string> $tags
	 * @return list<class-string>
	 */
	public function classesTagged(array $tags): array
	{
		$classes = [];
		foreach ($tags as $tag) {
			try {
				$services = $this->container->getServicesByTag($tag);
			} catch (Throwable $e) { // @codeCoverageIgnore a tagged service whose construction throws
				continue; // @codeCoverageIgnore a tagged service whose construction throws
			}

			foreach ($services as $service) {
				if (is_object($service)) {
					$classes[get_class($service)] = true;
				}
			}
		}

		return array_keys($classes);
	}

	/**
	 * The code of the classes outside PHPStan's phar: the content hash of each one's file and its parents', and the
	 * version of the package a file belongs to, which stands for the code the class runs besides it.
	 *
	 * @param list<class-string> $classes
	 * @return array{files: array<string, string>, packages: array<string, string>}
	 */
	public function classFiles(array $classes): array
	{
		$files = [];
		$packages = [];
		foreach ($classes as $className) {
			$class = new ReflectionClass($className);
			do {
				$file = $class->getFileName();
				if ($file !== false && strncmp($file, 'phar://', 7) !== 0 && !isset($files[$file])) {
					$files[$file] = (string) sha1_file($file);
					$package = $this->packages->packageOf($file);
					if ($package !== null) {
						$packages[$package] = $this->packages->versionOf($package);
					}
				}

				$class = $class->getParentClass();
			} while ($class !== false);
		}

		ksort($files, SORT_STRING);
		ksort($packages, SORT_STRING);

		return ['files' => $files, 'packages' => $packages];
	}

	/**
	 * @return list<string>
	 */
	private function fileList(string $parameter): array
	{
		$files = $this->container->getParameter($parameter);
		$list = [];
		foreach (is_array($files) ? $files : [] as $file) {
			if (is_string($file)) {
				$list[] = $file;
			}
		}

		return $list;
	}

	/**
	 * @return string|null '' for a missing file, null for one holding only sections the container answers
	 */
	private static function definitionsOf(string $file): ?string
	{
		if (!is_file($file)) {
			return ''; // @codeCoverageIgnore IO: a config file deleted after PHPStan loaded it
		}

		try {
			$extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
			if ($extension === 'neon') {
				$text = rtrim((string) file_get_contents($file));
				if (preg_match(self::OTHER_SECTION_LINE, $text) === 0) {
					return null;
				}

				$lines = self::definingLines($text);
				if ($lines !== null) {
					return sha1($lines);
				}

				$content = (new NeonAdapter([]))->load($file);
			} elseif ($extension === 'php') {
				$content = require $file;
			} else {
				$content = null;
			}
		} catch (Throwable $e) { // @codeCoverageIgnore a config file that throws when read again
			$content = null; // @codeCoverageIgnore a config file that throws when read again
		}

		if (!is_array($content)) {
			return (string) sha1_file($file);
		}

		foreach (self::CONTAINER_SECTIONS as $section) {
			unset($content[$section]);
		}

		return $content === [] ? null : sha1(serialize($content));
	}

	/**
	 * The lines of a NEON text outside the sections read from the container, without empty and comment lines.
	 *
	 * @return string|null null when the lines do not tell the sections: a multi-line string, an open bracket
	 */
	private static function definingLines(string $text): ?string
	{
		if (strpos($text, "'''") !== false || strpos($text, '"""') !== false) {
			return null;
		}

		$kept = '';
		$lines = (string) preg_replace('~^[ \t]*(?:#.*)?\R~m', '', $text . "\n");
		foreach ((array) preg_split('~^(?=[^ \t])~m', $lines, -1, PREG_SPLIT_NO_EMPTY) as $section) {
			$section = (string) $section;
			if (preg_match('~^(\w+):(?:\s|$)~', $section, $match) !== 1) {
				return null;
			}

			if (in_array($match[1], self::CONTAINER_SECTIONS, true)) {
				continue;
			}

			$opened = strlen(str_replace(['(', '[', '{'], '', $section));
			$closed = strlen(str_replace([')', ']', '}'], '', $section));
			if ($opened !== $closed) {
				return null;
			}

			$kept .= $section;
		}

		return $kept;
	}

	/**
	 * @param array<mixed> $parameters
	 * @param array<mixed> $path
	 */
	private static function without(array &$parameters, array $path): void
	{
		$key = array_shift($path);
		if ((!is_string($key) && !is_int($key)) || !array_key_exists($key, $parameters)) {
			return;
		}

		if ($path === []) {
			unset($parameters[$key]);
		} elseif (is_array($parameters[$key])) {
			self::without($parameters[$key], $path);
		}
	}

}
